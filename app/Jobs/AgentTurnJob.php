<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\AgentTurnProducer;
use App\Contracts\TracksSideEffects;
use App\Models\AiEmployee;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Agent\Admission\Admitted;
use App\Services\Agent\Admission\Wait;
use App\Services\Agent\Band;
use App\Services\Agent\TurnAdmission;
use App\Services\AgentRuntime\Pipeline\WorkflowRunWindow;
use App\Services\Chat\ChatTurnRunner;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One queued agent turn (ADR-0024 §1/§4/§41; ADR-0041 §C Option A). ALL turns —
 * chat, dashboard CTA, and cron — are now queued Agents-lane turns that drive
 * ChatTurnRunner, so blocks flush progressively at the identical cadence and
 * chat/tail can attach mid-run.
 *
 * Two dispatch shapes share this one job:
 *  - user-awaited (chat/CTA, `Band::Interactive`): the controller pre-creates the
 *    user + `queued` assistant rows and passes their ids, so the 202 carries a
 *    tail id and a contended turn has a real row to stamp `waiting`. The worker
 *    loads those rows and flips `queued → streaming`; it never creates them.
 *  - scheduled (cron/fan-out, `Band::Scheduled`): no row exists at dispatch, so
 *    the worker lazily creates the user + assistant rows once admitted (as before).
 *
 * Admission (ADR-0041 §C): the turn is gated in the worker by {@see TurnAdmission},
 * which absorbs the old AgentTurnLock slot logic. `admit()` returns Admitted (hold
 * the Permit for the whole turn, release in `finally`) or Wait — on Wait the row is
 * stamped `waiting` (the "waiting for your agent" UI) and the job releases itself
 * back to the queue (bounded by `retryUntil()`), never dropped. The conversation id
 * is part of the admission request because an interactive turn also takes a
 * per-thread slot (ENG-833), which is what queues a second chat ask behind the
 * first instead of interleaving two answers into one transcript.
 *
 * Failure policy (ADR §4): maxExceptions=1 — a thrown turn dead-letters at once
 * (no auto-retry that could double-run a side-effecting turn); a soft turn
 * failure with zero side-effecting tools gets ONE self-re-dispatch (scheduled
 * turns only — chat matches its old inline no-retry behavior). failed()
 * finalizes the row so a worker death never depends on the reaper. Admission
 * `Wait` releases (not exceptions) don't count against this.
 */
final class AgentTurnJob implements HasLane, HasReliabilityProfile, ShouldBeUnique, ShouldQueue
{
    use Batchable;
    use Queueable;
    use Reliable;
    use RoutedByLane;

    /** A real turn failure dead-letters immediately; slot-contention releases don't count here. */
    public int $maxExceptions = 1;

    public int $timeout;

    public function __construct(
        public readonly string $employeeId,
        public readonly int $conversationId,
        public readonly string $prompt,
        public readonly string $origin,
        public readonly string $idempotencyKey,
        public readonly int $attempt = 1,
        // The fairness band (ADR-0041 §C, ENG-815). An explicit dispatch-time
        // decision, orthogonal to $origin: chat/CTA are Interactive; cron and
        // the onboarding fan-out are Scheduled. Defaults to Scheduled — the
        // fail-safe band (capped, never granted the reserved interactive floor).
        public readonly Band $band = Band::Scheduled,
        // Set for user-awaited (chat) turns: the pre-created user + `queued`
        // assistant rows the controller persisted at dispatch. When set, the
        // worker loads and flips them instead of creating rows (ADR-0041 §G).
        public readonly ?int $assistantMessageId = null,
        public readonly ?int $userMessageId = null,
        // Inline image data-URLs (chat vision fallback) forwarded to the producer.
        /** @var array<int, string> */
        public readonly array $images = [],
        // When set, this turn is a workflow run the runtime OWNS (ENG-670): it
        // resolves a deterministic run window and injects a `=== RUN CONTEXT ===`
        // block (run_id, run_start, since) into the prompt so the skill reads a
        // real window instead of improvising one. Null → an ordinary turn; the
        // skill self-derives its window. `lookback` ("7d"/"24h") sizes `since`;
        // `runsPerWeek` feeds cadence-aware sizing in synthesis skills.
        public readonly ?string $workflow = null,
        public readonly ?string $lookback = null,
        public readonly ?int $runsPerWeek = null,
    ) {
        $this->routeToLane();
        // Band priority is the two-queue split drained in order under
        // balance=false (ADR-0041 §C.3/§F): interactive before scheduled. The
        // LaneRouter places the Agents lane on the `agents` connection; the band
        // picks which of its two queue names this turn lands on.
        $this->onQueue('agents-'.$this->band->value);
        $this->timeout = (int) config('agents.limits.queued_wall_seconds') + 60;
    }

    public function lane(): Lane
    {
        return Lane::Agents;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::Standard;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::AtMostOnce;
    }

    /** Idempotency-keyed dispatch: duplicates collapse while one is pending. */
    public function uniqueId(): string
    {
        return "agent-turn:{$this->idempotencyKey}:{$this->attempt}";
    }

    /**
     * Hold the uniqueness lock across the whole life of the turn — including any
     * time it spends queued waiting for a background permit — so a long wait can
     * never let a duplicate dispatch slip in behind it.
     */
    public function uniqueFor(): int
    {
        return $this->waitBudget() + $this->timeout;
    }

    /**
     * Bound how long the turn may live (waiting for a permit + running) before
     * the queue abandons it. Slot contention releases the job repeatedly; this
     * time window — not an attempt count — is what caps the wait, so a genuinely
     * wedged agent can't queue a turn forever.
     */
    public function retryUntil(): Carbon
    {
        return now()->addSeconds($this->waitBudget() + $this->timeout);
    }

    /** Max seconds a background turn may sit queued waiting for a free permit. */
    private function waitBudget(): int
    {
        return (int) config('agents.locks.queue_wait_seconds');
    }

    /**
     * How long to sit before re-attempting admission. Interactive turns use the
     * short fuse (ENG-833): a human is watching the "waiting for your agent"
     * loader, so re-checking on the 30s background cadence would show up as dead
     * air between the turn ahead settling and this one starting. Either way the
     * total wait stays bounded by retryUntil(), so this only trades queue chatter
     * for responsiveness.
     */
    private function backoffSeconds(): int
    {
        return (int) ($this->band === Band::Interactive
            ? config('agents.locks.interactive_backoff_seconds', 5)
            : config('agents.locks.backoff_seconds'));
    }

    public function handle(): void
    {
        // A cancelled batch (e.g. a first-plan run that was terminalized) must
        // not keep draining its remaining queued turns.
        if ($this->batch()?->cancelled()) {
            return;
        }

        $employee = AiEmployee::query()->find($this->employeeId);
        $conversation = ChatConversation::query()->find($this->conversationId);
        if ($employee === null || $conversation === null) {
            return;
        }

        // Cancel-at-pickup (ADR-0041 §G): a chat turn stopped while still queued/
        // waiting was flipped to `cancelled` by stop(); if the flag raced the
        // pickup, finalize it here before taking a slot. A row already terminal
        // (stop won) is a no-op. Only the pre-created chat row can be cancelled
        // this early — a scheduled turn has no row yet.
        if ($this->assistantMessageId !== null && $this->settleIfCancelledAtPickup()) {
            return;
        }

        // Admission (ADR-0041 §C): the TurnAdmission broker holds per-agent band
        // slots + the reserved global band floors. Admitted → run holding the
        // Permit (released in finally); Wait → stamp `waiting` and release this
        // job back onto the queue (bounded by retryUntil()) — queued work, never
        // dropped.
        $result = app(TurnAdmission::class)->admit($employee, $this->band, $this->conversationId);
        if ($result instanceof Wait) {
            $this->markWaiting();
            $this->release($this->backoffSeconds());

            return;
        }

        /** @var Admitted $result */
        $permit = $result->permit;
        try {
            if ($this->assistantMessageId !== null) {
                $this->runPreparedTurn($conversation);
            } else {
                $this->runTurn($employee, $conversation);
            }
        } finally {
            $permit->release();
        }
    }

    /**
     * The user-awaited (chat/CTA) shape: the controller already persisted the
     * user + `queued` assistant rows at dispatch. Flip the assistant `queued`/
     * `waiting` → `streaming` and drive the runner over the existing rows — the
     * worker never creates rows on this path (ADR-0041 §G). A soft failure does
     * NOT self-re-dispatch: chat keeps its old inline no-retry behavior (the user
     * sees the failed turn and can retry by hand).
     */
    private function runPreparedTurn(ChatConversation $conversation): void
    {
        // Claim the row with a GUARDED flip, matching every other terminal
        // transition here. stop() can land in the window between the at-pickup
        // check and this point (admission is a round trip), and it settles a
        // not-yet-running turn to `cancelled` outright — an unguarded forceFill
        // would resurrect that terminal row to `streaming`, put the loader back in
        // front of a user who just pressed stop, and burn a model call on a turn
        // they cancelled. Only a still-queued/waiting turn with no cancel pending
        // may start.
        $claimed = ChatMessage::query()
            ->whereKey($this->assistantMessageId)
            ->whereIn('run_status', ['queued', 'waiting'])
            ->whereNull('cancel_requested_at')
            ->update([
                'run_status' => 'streaming',
                'streamed_at' => now(),
                'stream_seq' => DB::raw('stream_seq + 1'),
            ]);
        if ($claimed === 0) {
            // Lost the claim: a cancel got in first (settle it so the row doesn't
            // sit non-terminal), or the row already advanced, settled, or vanished.
            $this->settleIfCancelledAtPickup();

            return;
        }

        $assistant = ChatMessage::query()->find($this->assistantMessageId);
        $userMessage = $this->userMessageId !== null ? ChatMessage::query()->find($this->userMessageId) : null;
        // Rows gone (conversation deleted between dispatch and pickup) — nothing
        // to produce.
        if ($assistant === null || $userMessage === null) {
            return;
        }

        $conversation->forceFill(['last_activity_at' => now()])->save();

        app(ChatTurnRunner::class)->run(
            $assistant,
            $userMessage,
            $this->prompt,
            $this->images,
            null,
            producerOpts: ['limits_profile' => $this->limitsProfile()],
        );
    }

    private function runTurn(AiEmployee $employee, ChatConversation $conversation): void
    {
        // Runtime-owned workflow run (ENG-670): resolve the run window BEFORE the
        // turn, then feed the resolved prompt to both the durable user message and
        // the runner. Window computation is best-effort — a bad lookback must never
        // sink the turn, so a failure just drops back to the skill's self-derived
        // window (no injected block).
        $prompt = $this->prompt;
        if ($this->workflow !== null) {
            $window = $this->openRunWindow();
            if ($window !== null) {
                $prompt .= $this->runContextBlock($window);
            }
        }

        $userMessage = $conversation->messages()->create([
            'ai_employee_id' => $employee->id,
            'role' => 'user',
            'text' => $prompt,
            'source' => $this->origin,
        ]);
        $assistant = $conversation->messages()->create([
            'ai_employee_id' => $employee->id,
            'role' => 'assistant',
            'text' => '',
            'blocks' => null,
            'run_status' => 'streaming',
            'streamed_at' => now(),
            'source' => $this->origin,
        ]);
        $conversation->forceFill(['last_activity_at' => now()])->save();

        app(ChatTurnRunner::class)->run(
            $assistant,
            $userMessage,
            $prompt,
            [],
            null,
            producerOpts: ['limits_profile' => $this->limitsProfile()],
        );

        $assistant->refresh();

        if ($assistant->run_status !== 'failed') {
            return;
        }

        // Side-effect-aware retry (ADR §4): one re-dispatch, and only when
        // nothing irreversible may have happened.
        $producer = app(AgentTurnProducer::class);
        // @phpstan-ignore-next-line instanceof.alwaysTrue (container may hold a producer without the tracker — treat as side-effecting)
        $hadSideEffects = ! $producer instanceof TracksSideEffects || $producer->lastTurnHadSideEffects();

        if ($hadSideEffects) {
            Log::error('AgentTurnJob — turn failed after side-effecting tools; dead-lettered.', [
                'employee_id' => $this->employeeId,
                'conversation_id' => $this->conversationId,
                'idempotency_key' => $this->idempotencyKey,
                'origin' => $this->origin,
            ]);

            return;
        }
        if ($this->attempt >= 2) {
            Log::error('AgentTurnJob — retry also failed; dead-lettered.', [
                'employee_id' => $this->employeeId,
                'idempotency_key' => $this->idempotencyKey,
            ]);

            return;
        }

        // A batched turn (the first-plan research fan-out) does NOT self-retry:
        // re-dispatching into the batch races its converge `finally` (a fast
        // attempt-1 failure would let the batch settle and run concept
        // development before the retry produces anything). The batch is already
        // best-effort (allowFailures) — a soft-failed stream just fails and
        // concept development runs on whatever the others produced. Standalone
        // turns (chat / cron / dispatch) keep the one-shot retry.
        if ($this->batch() !== null) {
            Log::warning('AgentTurnJob — batched turn failed; no self-retry (best-effort fan-out).', [
                'employee_id' => $this->employeeId,
                'idempotency_key' => $this->idempotencyKey,
            ]);

            return;
        }

        dispatch((new self(
            employeeId: $this->employeeId,
            conversationId: $this->conversationId,
            prompt: $this->prompt,
            origin: $this->origin,
            idempotencyKey: $this->idempotencyKey,
            attempt: $this->attempt + 1,
            band: $this->band,
            workflow: $this->workflow,
            lookback: $this->lookback,
            runsPerWeek: $this->runsPerWeek,
        ))->delay(now()->addSeconds((int) config('agents.locks.backoff_seconds'))));
    }

    /**
     * Resolve the run window (run_id, run_start, since?), or null if it could not
     * be computed — a bad lookback must never sink the turn, so the caller falls
     * back to the skill's self-derived window when this returns null.
     *
     * @return array<string, mixed>|null
     */
    private function openRunWindow(): ?array
    {
        try {
            return app(WorkflowRunWindow::class)->startRun(
                (string) $this->workflow,
                lookback: $this->lookback,
            );
        } catch (\Throwable $e) {
            Log::warning('AgentTurnJob — could not resolve the workflow run window; running without an injected block.', [
                'employee_id' => $this->employeeId,
                'workflow' => $this->workflow,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The `=== RUN CONTEXT ===` block the workflow skill reads for its window
     * (developing-ad-concepts step 1). Same delimiter style as the DELIVERY /
     * LANGUAGE blocks the dispatchers append.
     *
     * @param  array<string, mixed>  $window
     */
    private function runContextBlock(array $window): string
    {
        $lines = [
            'run_id: '.($window['run_id'] ?? ''),
            'run_start: '.($window['run_start'] ?? ''),
        ];
        if (isset($window['since'])) {
            $lines[] = 'since: '.$window['since'];
        }
        if ($this->runsPerWeek !== null) {
            $lines[] = 'runs_per_week: '.$this->runsPerWeek;
        }

        return PHP_EOL.PHP_EOL.'=== RUN CONTEXT ==='.PHP_EOL.implode(PHP_EOL, $lines);
    }

    /**
     * Stamp the pre-created chat row `waiting` when admission returns Wait
     * (ADR-0041 §C/§G) — the "waiting for your agent" state the tail/poll render.
     * The guard leaves a row that already advanced (streaming) or settled alone.
     * A scheduled turn has no row yet, so this is a no-op for it.
     */
    private function markWaiting(): void
    {
        if ($this->assistantMessageId === null) {
            return;
        }

        ChatMessage::query()
            ->whereKey($this->assistantMessageId)
            ->whereIn('run_status', ['queued', 'waiting'])
            ->update([
                'run_status' => 'waiting',
                // Bump the sequence so a tail reader notices the queued→waiting flip.
                'stream_seq' => DB::raw('stream_seq + 1'),
            ]);
    }

    /**
     * Cancel-at-pickup (ADR-0041 §G): stop() flips a not-yet-running chat turn to
     * `cancelled` instantly; if the flag only set `cancel_requested_at` (raced the
     * flip), finalize it here before admission. Returns true when the turn is
     * terminal and the worker must not run it.
     */
    private function settleIfCancelledAtPickup(): bool
    {
        $row = ChatMessage::query()->whereKey($this->assistantMessageId)->first(['run_status', 'cancel_requested_at']);
        if ($row === null) {
            return true; // row deleted — nothing to run
        }
        if (in_array($row->run_status, ['cancelled', 'failed', 'complete'], true)) {
            return true; // already settled (stop() won the race)
        }
        if ($row->cancel_requested_at !== null) {
            ChatMessage::query()
                ->whereKey($this->assistantMessageId)
                ->whereIn('run_status', ['queued', 'waiting'])
                ->update([
                    'run_status' => 'cancelled',
                    'stream_seq' => DB::raw('stream_seq + 1'),
                ]);

            return true;
        }

        return false;
    }

    /**
     * Worker death (timeout/OOM/deploy): finalize the row visibly so the
     * turn never depends on the reaper to settle. A chat turn targets its known
     * pre-created row across the non-terminal set (it may still be `queued`/
     * `waiting` if the worker died before producing); a scheduled turn keeps the
     * streaming-row heuristic keyed on its origin.
     */
    public function failed(?\Throwable $exception): void
    {
        $settled = [
            'run_status' => 'failed',
            'failed_reason' => 'job-failed',
            'stream_seq' => DB::raw('stream_seq + 1'),
        ];

        if ($this->assistantMessageId !== null) {
            // A turn that never began producing settles as `abandoned` — one of
            // ChatMessage::UNDELIVERED_REASONS, so the empty row STAYS in the thread
            // with its "Never started" + Retry affordance. `job-failed` is not on
            // that list, so an empty row carrying it is filtered out of show/poll
            // and the user's message would just vanish. That path is reachable for a
            // chat ask now that one can sit queued behind another turn (ENG-833) and
            // outlive its retryUntil window. A row that died mid-stream keeps
            // `job-failed`: it is a failure of a turn that had started.
            ChatMessage::query()
                ->whereKey($this->assistantMessageId)
                ->whereIn('run_status', ['queued', 'waiting'])
                ->update([...$settled, 'failed_reason' => 'abandoned']);
            ChatMessage::query()
                ->whereKey($this->assistantMessageId)
                ->where('run_status', 'streaming')
                ->update($settled);
        } else {
            ChatMessage::query()
                ->where('chat_conversation_id', $this->conversationId)
                ->where('role', 'assistant')
                ->where('run_status', 'streaming')
                ->where('source', $this->origin)
                ->latest('id')
                ->limit(1)
                ->update($settled);
        }

        Log::error('AgentTurnJob — job failed; turn finalized.', [
            'employee_id' => $this->employeeId,
            'conversation_id' => $this->conversationId,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * The in-process wall clock the runner enforces (ENG-817): band-derived, not
     * origin-derived. Interactive (chat/CTA) gets the 600s chat ceiling; Scheduled
     * gets the 1800s queued ceiling. The worker `timeout` (1860s) stays an outer
     * SIGKILL above both so the two band limits never collapse to one value.
     */
    private function limitsProfile(): string
    {
        return $this->band === Band::Interactive ? 'chat' : 'queued';
    }
}
