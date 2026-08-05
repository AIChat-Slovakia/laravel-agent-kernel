<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ChatMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ENG-592 (ADR-0024 §3): flip streaming chat rows stranded by a web-tier
 * death (deploy, fpm kill, OOM) to failed/interrupted so the UI can offer a
 * retry. Fail-visibly is the accepted recovery model — no resume machinery.
 *
 * ADR-0041 §G (gatekeeper round) adds a second clause for the Option-A dispatch
 * contract: a row is created `queued` at dispatch, before any producing, so it
 * has no streamed_at and the streaming clause never keys on it. If the worker
 * never settles it — Agents supervisor down across a long deploy, or the wait
 * budget expiring while still queued so the abandoned job is dropped — nothing
 * flips it and the user watches an eternal loader. The abandoned-row clause
 * settles rows in {queued, waiting} older than the full non-terminal budget.
 */
final class ReapStaleTurns extends Command
{
    protected $signature = 'chat:reap-stale-turns';

    protected $description = 'Fail streaming chat turns whose producer died, and abandoned queued/waiting turns';

    public function handle(): int
    {
        $reaped = $this->reapStaleStreaming();
        $abandoned = $this->reapAbandonedNonTerminal();

        if ($reaped > 0 || $abandoned > 0) {
            Log::info('ReapStaleTurns — settled stranded turns.', ['streaming' => $reaped, 'abandoned' => $abandoned]);
        }
        $this->info("reaped: {$reaped}; abandoned: {$abandoned}");

        return self::SUCCESS;
    }

    /** Clause 1 (unchanged): a `streaming` row whose producer died mid-stream. */
    private function reapStaleStreaming(): int
    {
        $threshold = now()->subSeconds(ChatMessage::STREAMING_STALE_SECONDS);

        return ChatMessage::query()
            ->where('run_status', 'streaming')
            ->where('streamed_at', '<=', $threshold)
            ->update([
                'run_status' => 'failed',
                'failed_reason' => 'interrupted',
                // Tail readers key on the sequence to notice the settle.
                'stream_seq' => DB::raw('stream_seq + 1'),
                // If the producer is not dead but WEDGED (2026-07-17 incident: a
                // silent LLM stream), it may wake long after this settle. Stamp
                // the cancel so its next checkpoint (ChatTurnRunner's onEvent)
                // throws TurnCancelledException and releases its background slot
                // + queue job immediately, instead of burning the remaining wall
                // budget producing output nobody will see (the row is settled).
                'cancel_requested_at' => now(),
            ]);
    }

    /**
     * Clause 2 (ADR-0041 §G): a `queued`/`waiting` row whose worker never settled
     * it. Aged by created_at (no streamed_at exists yet) against
     * {@see ChatMessage::abandonedAfterSeconds()}, which mirrors
     * AgentTurnJob::retryUntil() and is shared with the capacity probe so both
     * agree on when a queued row stops counting as live. No cancel stamp: the
     * turn never began producing, so there is no wedged producer to interrupt.
     */
    private function reapAbandonedNonTerminal(): int
    {
        $threshold = now()->subSeconds(ChatMessage::abandonedAfterSeconds());

        return ChatMessage::query()
            ->whereIn('run_status', ['queued', 'waiting'])
            ->where('created_at', '<=', $threshold)
            ->update([
                'run_status' => 'failed',
                'failed_reason' => 'abandoned',
                'stream_seq' => DB::raw('stream_seq + 1'),
            ]);
    }
}
