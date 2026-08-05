<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Contracts\AgentTurnProducer;
use App\Contracts\TracksUsage;
use App\Models\AiEmployee;
use App\Models\ChatMessage;
use App\Contracts\TurnBiller;
use Illuminate\Support\Str;

/**
 * Produces one assistant chat turn server-side (ADR-0019).
 *
 * The assistant row is created up front in a `streaming` state by the caller;
 * this runner drives the in-process producer stream to completion, writing the
 * growing block timeline to that row incrementally (so a reopened conversation
 * can tail it) and finalizing it when the stream ends — regardless of whether the
 * browser that started the turn is still connected. An optional `$forward`
 * callback lets a still-connected browser also receive the live typed events
 * token-level.
 *
 * The block reducer here MUST mirror the client-side one in Chat.vue so a
 * reloaded turn looks identical to the one that just streamed.
 */
final class ChatTurnRunner
{
    /** Don't hit the DB more than ~2.5×/s for incremental block writes. */
    private const PERSIST_THROTTLE_MS = 400;

    public function __construct(private readonly AgentTurnProducer $producer) {}

    /**
     * @param  ChatMessage  $assistant  the up-front `streaming` assistant row
     * @param  ChatMessage  $userMessage  the turn's user row (for run-id stamping)
     * @param  array<int, string>  $images  inline image data-URLs (vision fallback)
     * @param  (callable(array<string,mixed>):void)|null  $forward  live browser sink
     * @param  array<string, mixed>  $producerOpts  extra producer options (e.g. limits_profile for queued turns)
     */
    public function run(
        ChatMessage $assistant,
        ChatMessage $userMessage,
        string $agentMessage,
        array $images,
        ?callable $forward = null,
        array $producerOpts = [],
    ): void {
        $conversation = $assistant->conversation;
        $employee = $assistant->aiEmployee;

        // Both are invariants of a `streaming` assistant row; guard so a row
        // orphaned from its conversation/employee fails cleanly instead of a
        // hard 500 mid-stream.
        if ($conversation === null || $employee === null) {
            $assistant->forceFill(['run_status' => 'failed'])->save();
            if ($forward !== null) {
                $forward(['error' => 'This conversation is no longer available.']);
            }

            return;
        }

        $blocks = [];
        $deniedToolIds = [];
        $runId = null;
        $lastPersistMs = 0.0;
        $lastCancelCheckMs = 0.0;
        // final_message_only (ADR-0024 §22): drop interim narration text so only
        // the final answer survives. Mirrors AgentTurnRunner's $full reset; the
        // browser reducer applies the same rule from the employee config prop.
        $finalMessageOnly = $employee->finalMessageOnly();

        $full = '';
        try {
            $full = $this->producer->chatStream(
                $employee,
                $agentMessage,
                [...$producerOpts, 'sessionKey' => $conversation->session_key, 'images' => array_values($images)],
                function (array $event) use (
                    &$blocks, &$deniedToolIds, &$runId, &$lastPersistMs, &$lastCancelCheckMs, $assistant, $userMessage, $forward, $finalMessageOnly
                ): void {
                    // Cancellation checkpoint (ENG-596): always before a tool
                    // starts (a cancel must prevent the next side effect), and
                    // time-throttled otherwise. Throwing unwinds the producer —
                    // its contract stops streaming when $onEvent throws.
                    $checkpointMs = microtime(true) * 1000;
                    if (($event['type'] ?? null) === 'tool_start' || ($checkpointMs - $lastCancelCheckMs) >= 1000) {
                        $lastCancelCheckMs = $checkpointMs;
                        $cancelled = ChatMessage::query()->whereKey($assistant->id)->value('cancel_requested_at');
                        if ($cancelled !== null) {
                            throw new \App\Exceptions\TurnCancelledException('Stopped by the user.');
                        }
                    }
                    // Internal `run` marker (chatcmpl_… run id): stamp it on both
                    // turns immediately so an in-progress reconciler tick can join
                    // this turn by run id. Never a block, never forwarded.
                    if (($event['type'] ?? null) === 'run') {
                        $rid = (string) ($event['id'] ?? '');
                        if ($rid !== '' && $runId !== $rid) {
                            $runId = $rid;
                            $userMessage->forceFill(['gateway_run_id' => $rid])->save();
                            $assistant->forceFill(['gateway_run_id' => $rid])->save();
                        }

                        return;
                    }

                    if ($this->shouldHide($event, $deniedToolIds)) {
                        // Heartbeat even for hidden events (throttled): a healthy
                        // turn in a stretch of hidden work (file/shell plumbing)
                        // advances no visible block, so without this its
                        // streamed_at goes stale and the reaper falsely settles
                        // a live turn as interrupted.
                        if (($checkpointMs - $lastPersistMs) >= self::PERSIST_THROTTLE_MS) {
                            $lastPersistMs = $checkpointMs;
                            $assistant->forceFill(['streamed_at' => now()])->save();
                        }

                        return;
                    }

                    $this->accumulateBlock($blocks, $event, $finalMessageOnly);

                    // Persist the growing timeline on a throttle (and always on a
                    // tool/thinking boundary, which changes the visible shape) so a
                    // tail reader sees it advance without hammering the DB.
                    $type = $event['type'] ?? null;
                    $boundary = in_array($type, ['tool_start', 'tool_end', 'thinking_end'], true);
                    $nowMs = microtime(true) * 1000;
                    if ($boundary || ($nowMs - $lastPersistMs) >= self::PERSIST_THROTTLE_MS) {
                        $lastPersistMs = $nowMs;
                        $this->persistProgress($assistant, $blocks);
                    }

                    if ($forward !== null) {
                        $forward($event);
                    }
                },
            );
        } catch (\App\Exceptions\TurnCancelledException) {
            // The stop was requested — by the user, or by the stale-turn reaper
            // after it already settled this row as failed/interrupted (a wedged
            // producer that woke up late, 2026-07-17). Only finalize a row still
            // streaming: overwriting a reaper-settled row would relabel its
            // failure as a clean cancel and erase the retry affordance.
            $current = ChatMessage::query()->whereKey($assistant->id)->value('run_status');
            if ($current === 'streaming') {
                $this->finalize($assistant, $conversation, $blocks, $full, $runId, status: 'cancelled');
            }

            return;
        } catch (\Throwable $e) {
            // Gateway/client failures (RuntimeException) carry a user-appropriate
            // message ("Agent chat request failed."); anything else is unexpected
            // and gets a generic message plus a report.
            $clientError = $e instanceof \RuntimeException;
            if (! $clientError) {
                report($e);
            }

            // A silent stream that the new read_timeout aborts never reaches a
            // cancel checkpoint (no events arrive to throw TurnCancelledException),
            // so it lands here as a transport error. If the reaper already settled
            // this row (status != 'streaming') it stamped failed_reason='interrupted'
            // and the chat Retry affordance — finalizing over it would relabel the
            // failure and erase that Retry, so only finalize a row still streaming
            // (same guard as the TurnCancelledException path, 2026-07-17).
            $current = ChatMessage::query()->whereKey($assistant->id)->value('run_status');
            if ($current === 'streaming') {
                $this->finalize($assistant, $conversation, $blocks, $full, $runId, status: 'failed', failedReason: $e->getMessage());
            }

            if ($forward !== null && trim($full) === '') {
                $forward(['error' => $clientError ? $e->getMessage() : 'Something went wrong reaching your agent. Please try again.']);
            }

            return;
        } finally {
            // Bill the tokens this turn consumed (ENG-619) — on every exit path,
            // since a cancelled or failed turn still spent them. Laravel cohort
            // only; best-effort so a billing hiccup never breaks the SSE.
            $this->billTurnUsage($employee);
        }

        // Empty-final-message guard (2026-07-15 first-plan incident): the SDK
        // loop ends CLEANLY when the model's last response carries no tool calls
        // — even if it also carries no text (observed: gpt-5.5 finishing a long
        // research tool-loop with finish=stop and zero content tokens). Stamping
        // that `complete` buried the failure: an empty chat bubble, a workflow
        // receipt reading `ok`, and no retry. A turn that ends with neither
        // answer text nor a file deliverable is a FAILED turn — finalizing it as
        // such routes it into AgentTurnJob's side-effect-aware retry and flips
        // its workflow receipt to `failed`.
        if (trim($full) === '' && ! $this->hasFileBlock($blocks)) {
            $this->finalize($assistant, $conversation, $blocks, $full, $runId, status: 'failed', failedReason: 'empty-final-message');

            if ($forward !== null) {
                $forward(['error' => 'The agent finished without producing an answer. Please try again.']);
            }

            return;
        }

        $this->finalize($assistant, $conversation, $blocks, $full, $runId, status: 'complete');
    }

    /**
     * Whether the turn produced a file deliverable — a file-only answer (e.g. a
     * generated report with no closing text) is a real outcome, not an empty turn.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private function hasFileBlock(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['kind'] ?? null) === 'file') {
                return true;
            }
        }

        return false;
    }

    /**
     * Hand the just-finished turn's in-process token usage to the {@see TurnBiller}
     * (ENG-619). The in-process producer reports usage ({@see TracksUsage}); the
     * guard keeps this a safe no-op for any producer that doesn't.
     */
    private function billTurnUsage(AiEmployee $employee): void
    {
        if (! $this->producer instanceof TracksUsage) {
            return;
        }

        $usage = $this->producer->lastTurnUsage();
        if ($usage === null) {
            return;
        }

        try {
            app(TurnBiller::class)->bill($employee, $usage);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Write the current block list onto the streaming row and bump the sequence
     * so a tail reader detects the change.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private function persistProgress(ChatMessage $assistant, array $blocks): void
    {
        $assistant->forceFill([
            'blocks' => $blocks === [] ? null : $blocks,
            'stream_seq' => $assistant->stream_seq + 1,
            // Heartbeat: refresh streamed_at on every progress flush so the
            // stale-turn reaper (ChatMessage::STREAMING_STALE_SECONDS) only
            // settles turns whose producer genuinely stopped — not a healthy
            // long turn (e.g. a multi-tool first-plan research run that streams
            // for longer than the stale window). Without this, streamed_at is
            // stamped once at creation and any turn longer than the window is
            // falsely marked "interrupted" mid-work.
            'streamed_at' => now(),
        ])->save();
    }

    /**
     * Close the turn: flatten the answer text, tidy the block timeline, and mark
     * the row complete/failed. This row was created up front and stamped early,
     * so we just write the richer live result over it.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private function finalize(
        ChatMessage $assistant,
        \App\Models\ChatConversation $conversation,
        array $blocks,
        string $full,
        ?string $runId,
        string $status,
        ?string $failedReason = null,
    ): void {
        $text = trim($full);
        $assistant->forceFill([
            'text' => $text,
            'blocks' => $this->finalizeBlocks($blocks),
            'stream_seq' => $assistant->stream_seq + 1,
            'run_status' => $status,
            'gateway_run_id' => $runId ?? $assistant->gateway_run_id,
            'failed_reason' => $failedReason,
        ])->save();

        $conversation->forceFill(['last_activity_at' => now()])->save();
    }

    /**
     * ENG-529: low-level primitive tools (file/shell/editor plumbing) and
     * get_goal reads are hidden — never a block, never forwarded — so the reload
     * replay and the live view stay identical.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, bool>  $deniedToolIds  (by reference)
     */
    private function shouldHide(array $event, array &$deniedToolIds): bool
    {
        $type = $event['type'] ?? null;
        if ($type === 'tool_start') {
            $name = (string) ($event['name'] ?? '');
            if (HiddenTools::isLowLevelTool($name) || self::isGoalHidden($name)) {
                $deniedToolIds[(string) ($event['id'] ?? '')] = true;

                return true;
            }

            return false;
        }
        if ($type === 'tool_end') {
            return isset($deniedToolIds[(string) ($event['id'] ?? '')]);
        }

        return false;
    }

    /** Normalized tool name (letters only), so "Create goal…"/"create_goal" both match. */
    private static function normalizeToolName(string $name): string
    {
        return preg_replace('/[^a-z]/', '', strtolower($name)) ?? '';
    }

    /**
     * create_goal — the ONLY goal op rendered as a goal block. Each call shows a
     * fresh goal at its point in the timeline; a new goal supersedes the old one.
     * (ENG-547; update_goal display dropped per user request.)
     */
    public static function isGoalWrite(string $name): bool
    {
        return self::normalizeToolName($name) === 'creategoal';
    }

    /**
     * Silent goal ops — never a block, never forwarded: get_goal (a read),
     * update_goal (a legacy status recap), and update_todo (ticks one item; the
     * goal card moves via poll, so a tool row would just be noise).
     */
    public static function isGoalHidden(string $name): bool
    {
        $n = self::normalizeToolName($name);

        return $n === 'getgoal' || $n === 'updategoal' || $n === 'updatetodo';
    }

    /**
     * Reduce one streamed event into the ordered block list used for replay.
     *
     * @param  list<array<string, mixed>>  $blocks  (by reference)
     * @param  array<string, mixed>  $event
     * @param  bool  $finalMessageOnly  drop interim narration (text emitted
     *                                  before a tool) so only the final answer
     *                                  remains — mirrors AgentTurnRunner's
     *                                  $full reset and the client reducer.
     */
    public function accumulateBlock(array &$blocks, array $event, bool $finalMessageOnly = false): void
    {
        $type = $event['type'] ?? null;
        $last = $blocks === [] ? null : $blocks[array_key_last($blocks)];

        // A tool (or goal) starting means any text right before it was interim
        // narration, not the answer. Under final_message_only, drop it — the
        // real answer is the text that follows the LAST tool.
        if ($type === 'tool_start' && $finalMessageOnly && $last !== null && ($last['kind'] ?? null) === 'text') {
            array_pop($blocks);
            $last = $blocks === [] ? null : $blocks[array_key_last($blocks)];
        }

        switch ($type) {
            case 'thinking':
                if ($last !== null && $last['kind'] === 'thinking' && empty($last['done'])) {
                    $blocks[array_key_last($blocks)]['text'] .= (string) ($event['delta'] ?? '');
                } else {
                    $blocks[] = ['kind' => 'thinking', 'text' => (string) ($event['delta'] ?? ''), 'done' => false];
                }
                break;

            case 'thinking_end':
                if ($last !== null && $last['kind'] === 'thinking') {
                    $blocks[array_key_last($blocks)]['done'] = true;
                }
                break;

            case 'tool_start':
                if (self::isGoalWrite((string) ($event['name'] ?? ''))) {
                    // A re-issued goal updates the SAME block IN PLACE (ENG-547):
                    // the agent re-calls create_goal mid-turn to tick todos, and
                    // the goal must keep its one position in the timeline (where
                    // it was first set) rather than being removed and re-appended
                    // lower down — which made it visibly jump top→middle→end.
                    $text = (string) ($event['query'] ?? '');
                    foreach ($blocks as $i => $b) {
                        if (($b['kind'] ?? null) === 'goal') {
                            $blocks[$i]['text'] = $text;
                            break 2;
                        }
                    }
                    $blocks[] = [
                        'kind' => 'goal',
                        'id' => (string) ($event['id'] ?? Str::uuid()),
                        'text' => $text,
                    ];
                    break;
                }
                $blocks[] = [
                    'kind' => 'tool',
                    'id' => (string) ($event['id'] ?? Str::uuid()),
                    'name' => (string) ($event['name'] ?? 'Working…'),
                    'action' => $event['action'] ?? null,
                    'status' => 'running',
                    'query' => $event['query'] ?? null,
                    'entities' => [],
                ];
                break;

            case 'tool_end':
                $id = (string) ($event['id'] ?? '');
                foreach ($blocks as $i => $block) {
                    if ($block['kind'] === 'tool' && $block['id'] === $id) {
                        $blocks[$i]['status'] = (string) ($event['status'] ?? 'done');
                        if (isset($event['query'])) {
                            $blocks[$i]['query'] = $event['query'];
                        }
                        if (isset($event['entities']) && is_array($event['entities'])) {
                            $blocks[$i]['entities'] = array_values($event['entities']);
                        }
                        break;
                    }
                }
                break;

            case 'text':
                if ($last !== null && $last['kind'] === 'text') {
                    $blocks[array_key_last($blocks)]['text'] .= (string) ($event['delta'] ?? '');
                } else {
                    $blocks[] = ['kind' => 'text', 'text' => (string) ($event['delta'] ?? '')];
                }
                break;

            case 'file':
                // The fifth block kind (ADR-0024 §40). `path` is the durable
                // storage key; `url` is a short-lived signed link re-minted from
                // that path whenever the timeline is read back (blocks outlive
                // signatures).
                $blocks[] = [
                    'kind' => 'file',
                    'id' => (string) ($event['id'] ?? Str::uuid()),
                    'name' => (string) ($event['name'] ?? 'file'),
                    'size' => (int) ($event['size'] ?? 0),
                    'path' => (string) ($event['path'] ?? ''),
                    'url' => (string) ($event['url'] ?? ''),
                ];
                break;
        }
    }

    /**
     * Tidy the block list for storage: close any open thinking/tool block and
     * drop empty text/thinking blocks. Returns null when there's nothing
     * structured worth persisting beyond the flat `text` column.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>|null
     */
    public function finalizeBlocks(array $blocks): ?array
    {
        $clean = [];
        foreach ($blocks as $block) {
            if ($block['kind'] === 'thinking') {
                $block['done'] = true;
                if (trim((string) $block['text']) === '') {
                    continue;
                }
            }
            if ($block['kind'] === 'tool' && ($block['status'] ?? null) === 'running') {
                $block['status'] = 'done';
            }
            if ($block['kind'] === 'text' && trim((string) $block['text']) === '') {
                continue;
            }
            $clean[] = $block;
        }

        // Safety net for replayed/reconciled block lists: collapse any duplicate
        // goal blocks to the FIRST one, mirroring the live in-place update above
        // (the goal keeps the position where it was first set, ENG-547).
        $goalIdx = array_keys(array_filter($clean, static fn (array $b): bool => $b['kind'] === 'goal'));
        if (count($goalIdx) > 1) {
            array_shift($goalIdx);
            foreach ($goalIdx as $i) {
                unset($clean[$i]);
            }
            $clean = array_values($clean);
        }

        if ($clean === [] || (count($clean) === 1 && $clean[0]['kind'] === 'text')) {
            return null;
        }

        return $clean;
    }
}
