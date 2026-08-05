<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Runtime\RuntimeCapacityProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Runtime-capacity check (ADR-0024 §30). Watches the two things that bound this
 * architecture's capacity:
 *
 *  1. **In-flight chat turns.** Every browser tailing a live turn holds a php-fpm
 *     worker for the WHOLE turn — an SSE stream is not a short request. This is the
 *     ceiling people hit first and the one they least expect, because the box looks
 *     idle: CPU is low while every worker is blocked on a model.
 *  2. **Agents queue depth.** Background turns outrunning the worker pool.
 *
 * Thresholds come from `config('agent.capacity')` and should be re-derived for your
 * own worker counts — the defaults describe someone else's box.
 *
 * ⚠️ Read the values before you wire this to anything that interrupts a human.
 * Capacity spikes constantly and self-clears, so alerting on a single reading pages
 * for blips that had already resolved. Upstream this needed three consecutive
 * breaches (~15 min) before it was allowed to page, and the unconfirmed spikes were
 * still worth seeing in aggregate — "six trips today, max 71, never sustained" is the
 * useful warning, not any one of the six.
 */
final class CheckRuntimeCapacity extends Command
{
    protected $signature = 'agents:check-capacity';

    protected $description = 'Warn when in-flight chat turns or the agents queue backlog cross the capacity thresholds';

    public function handle(RuntimeCapacityProbe $probe): int
    {
        $this->check(
            label: 'inflight_chat_turns',
            value: $probe->inflightChatTurns(),
            threshold: (int) config('agent.capacity.inflight_chat_warn', 20),
            because: 'live chat turns are near the web-tier ceiling (each tailing browser holds a php-fpm worker for the whole turn)',
        );

        $this->check(
            label: 'agents_queue_depth',
            value: $probe->queueDepth(),
            threshold: (int) config('agent.capacity.queue_depth_warn', 50),
            because: 'the agents queue is backing up — background turns are outrunning the worker pool',
        );

        return self::SUCCESS;
    }

    private function check(string $label, int $value, int $threshold, string $because): void
    {
        if ($value < $threshold) {
            $this->line("  ok   {$label}={$value} (< {$threshold})");

            return;
        }

        Log::warning('runtime_capacity_alert', [
            'signal' => $label,
            'value' => $value,
            'threshold' => $threshold,
            'message' => $because,
        ]);

        $this->warn("[capacity] {$label}={$value} (>= {$threshold}) — {$because}");
    }
}
