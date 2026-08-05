<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\IntegrationProvider;
use App\Jobs\AgentTurnJob;
use App\Models\AiEmployee;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageFeedback;
use App\Services\Agent\AgentFileStore;
use App\Services\Agent\Band;
use App\Support\AgentCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Platform-side chat with the employee agent. The browser talks only to Laravel
 * (session auth + CSRF); Laravel runs the turn in-process via
 * {@see \App\Services\Chat\ChatTurnRunner}, so no agent credentials ever reach
 * the client.
 *
 * Conversations: in-app webchat threads are writable and keep their own session
 * key. Runs reconciled from other channels' session logs land as read-only
 * conversations.
 */
final class EmployeeChatController extends Controller
{
    private const MAX_DOWNLOAD_BYTES = 26_214_400; // 25 MiB

    private const UPLOAD_EXTENSIONS = [
        // documents / data
        'pdf', 'csv', 'txt', 'md', 'json', 'log', 'docx', 'xlsx', 'pptx', 'zip', 'html',
        // images (also accepted on disk so on-disk analysis tools can use them)
        'png', 'jpg', 'jpeg', 'gif', 'webp',
        // video / audio — the agent ingests these from media/inbound for analysis
        'mp4', 'mov', 'webm', 'm4v', 'avi', 'mkv', 'mp3', 'wav', 'm4a', 'ogg',
    ];

    private const MAX_UPLOAD_KB = 102_400; // 100 MB (video); PHP post/upload limits apply

    /** A turn that is still live: any non-terminal row, treating a stale `streaming` producer as dead (ADR-0041 §G). */
    private static function isActiveTurn(ChatMessage $m): bool
    {
        return in_array($m->run_status, ['queued', 'waiting'], true)
            || ($m->run_status === 'streaming' && $m->isStreaming());
    }

    /** GET /employees/{employee}/chat */
    public function show(Request $request, AiEmployee $employee): Response
    {
        $this->authorize('chat', $employee);

        $conversations = $employee->chatConversations()
            ->orderByDesc('last_activity_at')
            ->get([
                'id',
                'title',
                'source',
                'message_provider',
                'trigger',
                'last_activity_at',
                'is_read_only',
                'is_synced',
                'gateway_run_id',
                // Needed so the active conversation can surface its goal + todos
                // in the pinned header (ENG-547); $active is picked from this set.
                'goal_state',
            ]);

        $requestedId = (int) $request->query('conversation', 0);
        $startNew = $request->boolean('new');
        // Default to the newest real in-app thread. VM-originated runs (cron,
        // subagent, slack, heartbeat, internal) are hidden from the rail, so they
        // must never become the shown "current chat" — a `[cron:…]` thread leaking
        // into the header was exactly this bug. An explicit ?conversation= id can
        // still open a synced transcript read-only.
        $active = $startNew
            ? null
            : ($requestedId > 0
            ? $conversations->firstWhere('id', $requestedId)
            : $conversations->first(fn ($conversation): bool => $conversation->source === 'webchat'));

        $rawMessages = $active
            ? $active->messages()
                ->orderByRaw('COALESCE(gateway_timestamp, created_at)')
                ->orderBy('id')
                ->limit(500)
                ->get(['id', 'role', 'text', 'blocks', 'run_status', 'failed_reason', 'streamed_at', 'source', 'gateway_timestamp'])
            : collect();
        $history = $rawMessages
            ->reject(fn ($m) => self::isEmptySettledAssistant($m))
            ->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'text' => $m->text,
                'blocks' => $this->refreshFileUrls($m->blocks, $employee),
                // A turn still being produced server-side (ADR-0019) — the
                // client rejoins it via the tail endpoint on open. Stale rows
                // (crashed producer) report null so the UI doesn't spin.
                'run_status' => self::effectiveRunStatus($m),
                // 'interrupted' = the reaper settled a stranded turn (ENG-592);
                // the client renders a retry affordance for it.
                'failed_reason' => $m->failed_reason,
                'source' => $m->source,
                'gateway_timestamp' => $m->gateway_timestamp?->toISOString(),
            ])->values()->all();

        return Inertia::render('Employees/Chat', [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'status' => $employee->status->value,
                // Drives the client block reducer's interim-text drop so the
                // live view mirrors what the server persists (ADR-0024 §22).
                'final_message_only' => $employee->finalMessageOnly(),
            ],
            'suspended' => $employee->runtime_suspended_at !== null,
            'slack_connected' => $employee->integrations()
                ->where('provider', IntegrationProvider::SLACK)
                ->where('is_active', true)
                ->exists(),
            'integrations' => $employee->integrations()
                ->where('is_active', true)
                ->pluck('provider')
                ->map(fn ($p) => $p instanceof IntegrationProvider ? $p->value : (string) $p)
                ->unique()
                ->values()
                ->all(),
            'conversations' => $conversations->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'source' => $c->source,
                'message_provider' => $c->message_provider,
                'trigger' => $c->trigger,
                'last_activity_at' => $c->last_activity_at?->toISOString(),
                'is_read_only' => $c->is_read_only,
                'is_synced' => $c->is_synced,
                'gateway_run_id' => $c->gateway_run_id,
            ])->all(),
            'active_conversation_id' => $active?->id,
            // Goal + todo checklist (goal_state JSON) pinned above the transcript.
            'goal_state' => $active?->goal_state,
            'history' => $history,
            'last_message_id' => (int) $rawMessages->max('id'),
            'capabilities' => AgentCapabilities::all(),
            'initialPrompt' => mb_substr((string) $request->query('prompt', ''), 0, 8000) ?: null,
        ]);
    }

    /**
     * POST /employees/{employee}/chat/stream — start a chat turn (Option A,
     * ADR-0041 §C/§G). Chat has left the synchronous web tier: this persists the
     * user turn and an up-front `queued` assistant turn, dispatches an
     * Interactive-band {@see AgentTurnJob}, and returns **202 Accepted** with the
     * turn id. The browser watches via the DB-backed SSE `tail` — no WebSockets.
     * Contention is a queued/`waiting` row (the "waiting for your agent" state),
     * never a 409 refuse.
     *
     * JSON body: `{conversation:{id,title}, conversation_id, assistant_message_id,
     * user_message_id, run_status}`. A dispatch-time failure (Redis down) marks
     * the row `failed` and the client reads that from the tail — the failure no
     * longer surfaces on the POST.
     */
    public function stream(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('chat', $employee);

        $validated = $request->validate([
            'message' => 'nullable|string|max:8000',
            'conversation_id' => 'sometimes|nullable|integer',
            'images' => 'sometimes|array|max:4',
            'images.*' => ['string', 'starts_with:data:image/', 'max:7000000'],
            // Images (up to 4) now ride along in `files` as media/inbound paths
            // alongside documents (ENG-531), so the cap must cover both — 4 images
            // + a handful of docs — not the old docs-only limit of 5.
            'files' => 'sometimes|array|max:9',
            // A file reference is an inbound object-storage key the upload
            // endpoint minted for THIS employee (agents/{id}/inbound/…); the
            // store tenancy-fences reads on top of this.
            'files.*.path' => ['required_with:files', 'string', 'starts_with:agents/'.$employee->id.'/inbound/'],
            'files.*.name' => ['required_with:files', 'string', 'max:255'],
        ]);

        $message = (string) ($validated['message'] ?? '');
        $images = $validated['images'] ?? [];
        $files = $validated['files'] ?? [];

        if ($message === '' && $images === [] && $files === []) {
            abort(422, 'Nothing to send.');
        }
        if ($employee->runtime_suspended_at !== null) {
            abort(409, 'Your agent is paused — you’re out of credits. Top up to start chatting again.');
        }

        $requestedConversationId = $validated['conversation_id'] ?? null;
        $conversation = $this->ensureConversation($employee, $requestedConversationId);
        // Writable threads: ordinary webchat, and `scheduled` per-job threads
        // (ENG-617) — a reply there is a normal follow-up turn to the same agent.
        // VM-reconciled transcripts (synced, or any other source) stay read-only.
        if ($conversation->is_read_only || ! in_array($conversation->source ?? 'webchat', ['webchat', 'scheduled'], true)) {
            abort(409, 'This synced conversation is read-only.');
        }

        // Thread queue depth (ENG-833). A send while a turn is in flight is
        // ACCEPTED and queued behind it — it used to be discarded outright (one
        // active turn per conversation), which is why a second ask silently went
        // nowhere and the user had to send it again. The depth is what bounds the
        // pile-up: `chat.max_live_turns_per_thread` live rows (one producing plus
        // the rest queued), and TurnAdmission's per-conversation slot is what
        // actually keeps them one-at-a-time so two answers never interleave.
        //
        // Only a send PAST the depth still hands the draft back. `attached` marks
        // that outcome as different from a send: this text was never persisted and
        // nothing will answer it, so a client that treated the 202 as acceptance
        // would clear the composer, show a user bubble that does not exist
        // server-side, and then render another turn's reply underneath it. The flag
        // is what lets the client keep the draft.
        //
        // `isActiveTurn` (not a bare run_status test) is the definition of live, so
        // a `streaming` row whose producer went stale never blocks the thread.
        $live = $conversation->messages()
            ->where('role', 'assistant')
            ->whereIn('run_status', ['queued', 'waiting', 'streaming'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (ChatMessage $m): bool => self::isActiveTurn($m));
        if ($live->count() >= (int) config('agents.chat.max_live_turns_per_thread', 2)) {
            $newest = $live->first();

            return response()->json([
                'conversation' => ['id' => $conversation->id, 'title' => $conversation->title],
                'conversation_id' => $conversation->id,
                'assistant_message_id' => $newest?->id,
                'user_message_id' => null,
                'attached' => true,
                'run_status' => $newest !== null ? self::effectiveRunStatus($newest) : null,
            ], 202);
        }

        // What the agent receives: the user text plus any attached file paths it
        // can read (images also ride inline as a vision fallback).
        $agentMessage = $message;
        if ($files !== []) {
            $paths = implode("\n", array_map(static fn ($f) => '- '.$f['path'], $files));
            $agentMessage = trim($message."\n\nThe user attached files you can read by path:\n".$paths);
        }

        // Persist the user turn AND an up-front `queued` assistant turn BEFORE
        // dispatch (ADR-0041 §G): the 202 carries a tail id, a reopened
        // conversation can rejoin, and a contended turn has a real row to stamp
        // `waiting`. We never tear the thread back down — a message the user
        // actually sent is never a "stray New chat".
        $userMessage = $conversation->messages()->create([
            'ai_employee_id' => $employee->id,
            'role' => 'user',
            'text' => $this->composeUserText($message, $images, $files),
            'source' => 'platform',
        ]);
        $assistant = $conversation->messages()->create([
            'ai_employee_id' => $employee->id,
            'role' => 'assistant',
            'text' => '',
            'blocks' => null,
            'run_status' => 'queued',
            'streamed_at' => null,
            'source' => 'platform',
        ]);
        $conversation->forceFill([
            'last_activity_at' => now(),
            'title' => $this->titleFor($conversation, $message),
        ])->save();

        $payload = [
            'conversation' => ['id' => $conversation->id, 'title' => $conversation->title],
            'conversation_id' => $conversation->id,
            'assistant_message_id' => $assistant->id,
            'user_message_id' => $userMessage->id,
            // This text WAS persisted and a turn was dispatched for it — the
            // counterpart of the dup guard's `attached: true` above.
            'attached' => false,
        ];

        // Dispatch-time failure is a new surface (ADR-0041 §G): if the enqueue
        // itself fails (Redis down), mark the row `failed` synchronously so the
        // client never tails a row that never produces.
        try {
            AgentTurnJob::dispatch(
                employeeId: $employee->id,
                conversationId: $conversation->id,
                prompt: $agentMessage,
                origin: 'platform',
                idempotencyKey: "chat:{$conversation->id}:{$assistant->id}",
                band: Band::Interactive,
                assistantMessageId: $assistant->id,
                userMessageId: $userMessage->id,
                images: array_values($images),
            );
        } catch (\Throwable $e) {
            report($e);
            $assistant->forceFill([
                'run_status' => 'failed',
                'failed_reason' => 'dispatch-failed',
                'stream_seq' => $assistant->stream_seq + 1,
            ])->save();

            return response()->json([...$payload, 'run_status' => 'failed'], 202);
        }

        return response()->json([...$payload, 'run_status' => 'queued'], 202);
    }

    /**
     * GET /employees/{employee}/chat/tail?conversation_id=&message_id= — attach
     * to a turn being produced server-side and stream snapshots of its growing
     * block timeline until it finalizes (ADR-0019). This is how a reopened
     * conversation rejoins an in-flight run. Read-only: it never drives the turn.
     * SSE frames: `{type:'snapshot', blocks, run_status}` then `{done, ...}`.
     */
    public function tail(Request $request, AiEmployee $employee): StreamedResponse
    {
        $this->authorize('chat', $employee);

        $validated = $request->validate([
            'conversation_id' => 'required|integer',
            'message_id' => 'sometimes|integer',
        ]);

        $conversation = $employee->chatConversations()
            ->where('id', (int) $validated['conversation_id'])
            ->firstOrFail();

        $assistant = $conversation->messages()
            ->where('role', 'assistant')
            ->when(
                isset($validated['message_id']),
                fn ($q) => $q->where('id', (int) $validated['message_id']),
                fn ($q) => $q->orderByDesc('id'),
            )
            ->first();

        return response()->stream(function () use ($assistant, $employee) {
            @set_time_limit(0);

            $send = static function (array $event): bool {
                if (connection_aborted()) {
                    return false;
                }
                echo 'data: '.json_encode($event)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();

                return ! connection_aborted();
            };

            if (! $assistant instanceof ChatMessage) {
                $send(['done' => true, 'message_id' => null, 'run_status' => null]);

                return;
            }

            $lastSeq = -1;
            $deadline = time() + ChatMessage::STREAMING_STALE_SECONDS;
            while (true) {
                $assistant->refresh();
                if ($assistant->stream_seq !== $lastSeq) {
                    $lastSeq = $assistant->stream_seq;
                    if (! $send(['type' => 'snapshot', 'blocks' => $this->tailBlocks($assistant, $employee), 'run_status' => self::effectiveRunStatus($assistant)])) {
                        return; // browser left; the producer keeps going regardless
                    }
                }
                // Keep watching while the turn is live — including the pre-producing
                // `queued`/`waiting` window (ADR-0041 §G), where the row carries no
                // blocks yet and the client shows the loader. Stop when it settled,
                // went stale (crashed producer), or we hit the cap — the client then
                // falls back to its poll/reconciler.
                if (! self::isActiveTurn($assistant) || time() >= $deadline) {
                    break;
                }
                usleep(300_000);
            }

            $assistant->refresh();
            $send([
                'done' => true,
                'message_id' => $assistant->id,
                'run_status' => self::effectiveRunStatus($assistant),
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * The block timeline a tailing client should render.
     *
     * `ChatTurnRunner::finalizeBlocks()` deliberately stores `null` when a turn's
     * whole timeline is a single text block — the flat `text` column already
     * carries it, so there's no structure worth persisting. Mid-turn, though,
     * `persistProgress()` DOES store that text block, so a plain answer (no
     * tools, no thinking — the common case) goes blocks:[text] → blocks:null as
     * it completes. Streaming that final state verbatim would hand the client an
     * empty timeline and blank the answer at the very moment the turn finishes.
     *
     * So synthesize the trivial block here, at the boundary that owns the
     * timeline, rather than teaching every client about the storage shortcut.
     * This is the same fallback the page's history normalizer applies (Chat.vue
     * `normalize()`), which is why a reload always showed the answer the live
     * tail had just dropped.
     *
     * @return list<array<string, mixed>>
     */
    private function tailBlocks(ChatMessage $assistant, AiEmployee $employee): array
    {
        $blocks = $this->refreshFileUrls($assistant->blocks, $employee) ?? [];
        if ($blocks !== []) {
            return array_values($blocks);
        }

        return trim((string) $assistant->text) === ''
            ? []
            : [['kind' => 'text', 'text' => (string) $assistant->text]];
    }

    /**
     * The run status to report to the client: a `streaming` row whose producer
     * has gone stale (platform-host crash mid-turn) reports null so the UI stops
     * spinning and defers to the VM reconciler backstop.
     */
    private static function effectiveRunStatus(ChatMessage $m): ?string
    {
        if ($m->run_status === 'streaming') {
            return $m->isStreaming() ? 'streaming' : null;
        }

        return $m->run_status;
    }

    /**
     * A settled assistant turn that produced nothing (e.g. a gateway error before
     * any text/blocks) — hidden from the thread so a reload never shows a blank
     * bubble. Turns that settled UNDELIVERED are kept even when empty
     * ({@see ChatMessage::UNDELIVERED_REASONS}): they carry the "Retry"
     * affordance, and hiding them would leave the user's message hanging with no
     * explanation. That list, not a single reason, is the test — Option A added
     * `abandoned` (reaped queued row) and `dispatch-failed` (the enqueue threw)
     * alongside the original `interrupted`, and both were silently swallowed here.
     *
     * SETTLED is the load-bearing word, so the test is `! isActiveTurn()` — the one
     * definition of live — not "not streaming". Option A (ADR-0041 §G) made
     * legitimately-empty non-terminal rows the normal case: a turn is persisted
     * `queued` at dispatch and carries no text or blocks until a worker picks it up.
     * Filtering those out dropped in-flight turns from `show`/`poll`, so a reload
     * during the queued/`waiting` window lost the assistant bubble and left the
     * client with no row to reattach its tail to.
     */
    private static function isEmptySettledAssistant(ChatMessage $m): bool
    {
        return $m->role === 'assistant'
            && ! self::isActiveTurn($m)
            && ! in_array((string) $m->failed_reason, ChatMessage::UNDELIVERED_REASONS, true)
            && trim((string) $m->text) === ''
            && empty($m->blocks);
    }

    /**
     * GET /employees/{employee}/chat/poll?conversation_id=&after= — new messages
     * in a conversation since `after` (the client's highest seen id). This also
     * surfaces rows inserted by VM session reconciliation.
     */
    /**
     * POST /employees/{employee}/chat/stop — request cancellation of the
     * conversation's in-flight turns (ENG-596, ADR-0024 §3). The flag lands on
     * the assistant row; the producer's loop checkpoints pick it up within a
     * step.
     *
     * EVERY live turn in the thread is stopped, not just the newest (ENG-833): a
     * thread can now hold a producing turn plus queued ones behind it, and one
     * press of Stop means "stop what you're doing" — cancelling only the newest
     * would leave the queued ask to start up on its own right after the user asked
     * for silence, with the composer already back in Send mode.
     */
    public function stop(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('chat', $employee);

        $validated = $request->validate(['conversation_id' => ['required', 'integer']]);
        $conversation = $employee->chatConversations()->whereKey($validated['conversation_id'])->firstOrFail();

        // Any non-terminal turn is stoppable now (ADR-0041 §G): a queued/waiting
        // turn that has not begun producing, as well as a streaming one.
        $live = $conversation->messages()
            ->where('role', 'assistant')
            ->whereIn('run_status', ['queued', 'waiting', 'streaming'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (ChatMessage $m): bool => self::isActiveTurn($m));
        if ($live->isEmpty()) {
            abort(404, 'No turn is currently running in this conversation.');
        }

        // The flag drives the streaming producer's in-loop checkpoint and the
        // worker's at-pickup check. Additionally, flip a not-yet-running turn to
        // `cancelled` instantly with a guarded UPDATE — a queued/waiting row has
        // no producer to interrupt, so the flag alone would leave it spinning
        // until a worker picks it up. A streaming row is untouched here and falls
        // back to the checkpoint.
        foreach ($live as $turn) {
            $turn->forceFill(['cancel_requested_at' => now()])->save();
        }
        ChatMessage::query()
            ->whereIn('id', $live->pluck('id')->all())
            ->whereIn('run_status', ['queued', 'waiting'])
            ->update([
                'run_status' => 'cancelled',
                'stream_seq' => DB::raw('stream_seq + 1'),
            ]);

        return response()->json([
            'status' => 'stopping',
            'message_id' => $live->first()->id,
            'message_ids' => $live->pluck('id')->values()->all(),
        ]);
    }

    public function poll(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('chat', $employee);

        $validated = $request->validate([
            'conversation_id' => 'required|integer',
            'after' => 'sometimes|integer',
        ]);

        $conversation = $employee->chatConversations()
            ->where('id', (int) $validated['conversation_id'])
            ->firstOrFail();

        $messages = $conversation->messages()
            ->where('id', '>', (int) ($validated['after'] ?? 0))
            ->orderByRaw('COALESCE(gateway_timestamp, created_at)')
            ->orderBy('id')
            ->get(['id', 'role', 'text', 'blocks', 'run_status', 'streamed_at', 'source', 'gateway_timestamp'])
            ->reject(fn ($m) => self::isEmptySettledAssistant($m))
            ->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'text' => $m->text,
                'blocks' => $m->blocks,
                'run_status' => self::effectiveRunStatus($m),
                'source' => $m->source,
                'gateway_timestamp' => $m->gateway_timestamp?->toISOString(),
            ])->values();

        return response()->json([
            'messages' => $messages->map(fn ($m) => [...$m, 'blocks' => $this->refreshFileUrls($m['blocks'], $employee)]),
            'is_synced' => $conversation->is_synced,
            // Goal + todos, so the pinned card ticks off as the agent completes
            // steps mid-turn (update_todo writes goal_state; the SSE stream
            // doesn't carry it, so the ~4s poll is what moves the card).
            'goal_state' => $conversation->goal_state,
        ]);
    }

    /** DELETE /employees/{employee}/chat/conversations/{conversation} */
    public function destroyConversation(AiEmployee $employee, ChatConversation $conversation): JsonResponse
    {
        $this->authorize('chat', $employee);
        abort_unless($conversation->ai_employee_id === $employee->id, 404);
        // Only VM-only threads (Slack, cron, …) are undeletable. A webchat thread
        // the user owns stays deletable even after the session-sync reporter has
        // stamped `is_synced` on it — that flag marks "reconciled from the VM",
        // not "read-only".
        abort_if($conversation->is_read_only, 409, 'Synced VM conversations cannot be deleted.');

        $conversation->delete(); // cascades messages

        return response()->json(['ok' => true]);
    }

    /** Negative-feedback issue categories the modal offers (also the allow-list). */
    public const FEEDBACK_ISSUE_TYPES = [
        'inaccurate',
        'not_followed',
        'unhelpful',
        'over_refusal',
        'offensive',
        'other',
    ];

    /**
     * POST /employees/{employee}/chat/feedback — record a thumbs up / down verdict
     * on a settled assistant turn, with the optional issue type + details the
     * feedback modal collects. Stored per agent; re-submitting updates the
     * standing verdict for that (message, user).
     */
    public function feedback(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('chat', $employee);

        $validated = $request->validate([
            'message_id' => ['required', 'integer'],
            'sentiment' => ['required', 'string', 'in:positive,negative'],
            'issue_type' => ['nullable', 'string', 'in:'.implode(',', self::FEEDBACK_ISSUE_TYPES)],
            'details' => ['nullable', 'string', 'max:4000'],
        ]);

        // The message must be an assistant turn belonging to this agent — never
        // let feedback attach to another tenant's message id.
        $message = ChatMessage::query()
            ->where('id', $validated['message_id'])
            ->where('ai_employee_id', $employee->id)
            ->where('role', 'assistant')
            ->first();
        abort_if($message === null, 404, 'Message not found.');

        // An issue type only makes sense on negative feedback.
        $issueType = $validated['sentiment'] === 'negative' ? ($validated['issue_type'] ?? null) : null;

        $feedback = ChatMessageFeedback::updateOrCreate(
            [
                'chat_message_id' => $message->id,
                'user_id' => $request->user()?->id,
            ],
            [
                'ai_employee_id' => $employee->id,
                'chat_conversation_id' => $message->chat_conversation_id,
                'sentiment' => $validated['sentiment'],
                'issue_type' => $issueType,
                'details' => $validated['details'] ?? null,
            ],
        );

        return response()->json(['ok' => true, 'id' => $feedback->id]);
    }

    /**
     * Re-mint the signed download URL on every `file` block before it reaches
     * the browser (ADR-0024 §40). Blocks are durable but signatures expire, so
     * the stored `path` is the source of truth and the `url` is derived fresh
     * at read time. A block whose file has since been pruned keeps its (dead)
     * url — the card renders, the click 404s, which is the honest outcome.
     *
     * @param  array<int, array<string, mixed>>|null  $blocks
     * @return array<int, array<string, mixed>>|null
     */
    private function refreshFileUrls(?array $blocks, AiEmployee $employee): ?array
    {
        if ($blocks === null) {
            return null;
        }
        $store = app(AgentFileStore::class);

        return array_map(function (array $block) use ($store, $employee): array {
            $path = (string) ($block['path'] ?? '');
            if (($block['kind'] ?? null) === 'file' && $path !== '' && $store->exists($employee, $path)) {
                $block['url'] = $store->signedDownloadUrl($employee, $path);
            }

            return $block;
        }, $blocks);
    }

    /**
     * POST /employees/{employee}/chat/upload — accept a non-image file and place
     * it in the agent's read-only media dir so it can open it by path. Returns
     * the absolute path the chat then references in the next message.
     */
    public function upload(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('chat', $employee);

        $request->validate(['file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB]]);

        $file = $request->file('file');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, self::UPLOAD_EXTENSIONS, true)) {
            abort(422, 'That file type isn’t supported.');
        }

        // Store on the object-storage disk under the employee's inbound prefix
        // and hand back the storage key — a stable reference the next message
        // carries and the turn's tools read (ADR-0024 §23).
        $key = app(AgentFileStore::class)->storeInbound($employee, $file);

        return response()->json(['path' => $key, 'name' => $file->getClientOriginalName()]);
    }

    /**
     * GET /employees/{employee}/chat/file?path=… — download a file the agent
     * produced in its workspace. Read-only over SSH, confined to the workspace
     * subtree, with sensitive files and path traversal refused.
     */
    public function downloadFile(Request $request, AiEmployee $employee): HttpResponse
    {
        $this->authorize('chat', $employee);

        // Serve from the object-storage disk behind a short-lived signed URL
        // (ADR-0024 §23). The signature (expiry) is the capability; the
        // reference is tenancy-fenced by the store.
        abort_unless($request->hasValidSignature(), 403, 'This download link is invalid or has expired.');

        $store = app(AgentFileStore::class);
        $ref = (string) $request->query('path', '');
        abort_unless($store->exists($employee, $ref), 404, 'File not found.');
        abort_if($store->size($employee, $ref) > self::MAX_DOWNLOAD_BYTES, 413, 'That file is too large to download here.');

        $bytes = $store->get($employee, $ref);
        $name = basename($ref);

        return response($bytes, 200, [
            'Content-Type' => $this->guessMime($name),
            'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', $name).'"',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Resolve the target conversation: an explicit id (scoped to the employee),
     * or — when none is given (a fresh "New chat" or the very first message) — a
     * brand-new conversation. We deliberately do NOT fall back to the latest
     * conversation, so "New chat" always starts a separate thread.
     */
    private function ensureConversation(AiEmployee $employee, ?int $id): ChatConversation
    {
        if ($id !== null && $id > 0) {
            return $employee->chatConversations()->findOrFail($id);
        }

        return $this->createConversation($employee);
    }

    private function createConversation(AiEmployee $employee): ChatConversation
    {
        return $employee->chatConversations()->create([
            'title' => 'New chat',
            'session_key' => 'webchat:'.$employee->id.':'.Str::uuid(),
            'source' => 'webchat',
            'is_read_only' => false,
            'is_synced' => false,
            'last_activity_at' => now(),
        ]);
    }

    /** Title a fresh conversation from its first user message. */
    private function titleFor(ChatConversation $conversation, string $message): string
    {
        if ($conversation->title !== 'New chat' || trim($message) === '') {
            return $conversation->title;
        }

        return Str::limit(trim($message), 48);
    }

    /** Persisted user-turn text — the message plus brief attachment markers. */
    private function composeUserText(string $message, array $images, array $files): string
    {
        $markers = [];
        if ($images !== []) {
            $markers[] = count($images).' image'.(count($images) > 1 ? 's' : '');
        }
        foreach ($files as $f) {
            $markers[] = (string) ($f['name'] ?? 'file');
        }

        $text = trim($message);
        if ($markers !== []) {
            $text = trim($text.' ['.implode(', ', $markers).']');
        }

        return $text === '' ? '[attachment]' : $text;
    }

    private function guessMime(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'txt', 'md', 'log' => 'text/plain',
            'csv' => 'text/csv',
            'json' => 'application/json',
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'html', 'htm' => 'text/html',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };
    }
}
