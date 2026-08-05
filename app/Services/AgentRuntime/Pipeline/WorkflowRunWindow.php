<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Pipeline;

use Illuminate\Support\Carbon;

/**
 * The deterministic run window a scheduled workflow turn is given: a stable run
 * id, the run start, and (when a lookback is declared) the `since` boundary the
 * skill reads instead of guessing its own.
 *
 * AgentTurnJob injects the result as the `=== RUN CONTEXT ===` block, so a
 * cron-driven turn and a hand-dispatched one see the same window vocabulary.
 *
 * This class is pure — it computes, it does not persist. The upstream product
 * paired it with a receipt ledger (`workflow-run` records: started → ok/failed,
 * with prior-started runs marked abandoned) so a crashed worker left an audit
 * trail. That ledger was built on the structured record store and does not ship
 * here. If you need run auditing, persist {@see startRun()}'s return value plus a
 * terminal status against your own model; nothing in the runtime reads it back.
 */
final class WorkflowRunWindow
{
    private const ISO_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** The deterministic run id: r_{workflow}_{stamp}, stamp = run_start sans - and :. */
    public function runId(string $workflow, string $runStart): string
    {
        $stamp = str_replace(['-', ':'], '', $runStart);

        return "r_{$workflow}_{$stamp}";
    }

    /** Parse a lookback window "<int>h" / "<int>d" into seconds (throws on bad input). */
    public function parseLookbackSeconds(string $value): int
    {
        if (preg_match('/^(\d+)([hd])$/', trim($value), $m) !== 1) {
            throw new \InvalidArgumentException("--lookback must be <int>h or <int>d (e.g. 24h, 7d), got \"{$value}\"");
        }

        return (int) $m[1] * ($m[2] === 'h' ? 3600 : 86400);
    }

    /**
     * Compute the window for a run starting now.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed> run_id, workflow, scope, run_start, run_date, since?
     */
    public function startRun(string $workflow, array $scope = [], ?string $lookback = null, ?Carbon $now = null): array
    {
        $now ??= Carbon::now('UTC');
        $runStart = $now->format(self::ISO_FORMAT);

        $out = [
            'run_id' => $this->runId($workflow, $runStart),
            'workflow' => $workflow,
            'scope' => $scope,
            'run_start' => $runStart,
            'run_date' => $now->format('Y-m-d'),
        ];

        if ($lookback !== null && $lookback !== '') {
            $out['since'] = $now->copy()->subSeconds($this->parseLookbackSeconds($lookback))->format(self::ISO_FORMAT);
        }

        return $out;
    }
}
