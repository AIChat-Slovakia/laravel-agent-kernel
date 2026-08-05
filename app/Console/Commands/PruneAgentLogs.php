<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\AgentLlmCall;
use App\Models\AgentToolLog;
use App\Models\AgentToolRun;
use App\Models\LiteLlmSpendSnapshot;
use App\Models\LlmUsageSnapshot;
use Illuminate\Console\Command;

final class PruneAgentLogs extends Command
{
    private const DELETE_CHUNK = 5000;

    protected $signature = 'app:prune-agent-logs
                            {--dry-run : Report counts without deleting}
                            {--days=14 : Retention window in days}';

    protected $description = 'Delete agent_tool_logs, activity_logs, llm_usage_snapshots, agent_llm_calls, agent_tool_runs, litellm_spend_snapshots, pipeline_run_outcomes rows older than the retention window (never chat_messages — that is chat history, ENG-620)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');

        $this->line("Cutoff: {$cutoff->toIso8601String()} ({$days} days ago)");
        if ($dryRun) {
            $this->warn('DRY RUN — no rows will be deleted.');
        }

        // Prunable observability side-tables ONLY. chat_messages/blocks are the
        // durable chat history and are deliberately absent here (ENG-620).
        $targets = [
            AgentToolLog::class => 'agent_tool_logs',
            ActivityLog::class => 'activity_logs',
            LlmUsageSnapshot::class => 'llm_usage_snapshots',
            AgentLlmCall::class => 'agent_llm_calls',
            AgentToolRun::class => 'agent_tool_runs',
            // ENG-920: this one had no retention at all and reached 1,172,384
            // rows on prod off the back of a per-minute audit job. The durable
            // record of spend is employee_llm_usage; these are samples.
            LiteLlmSpendSnapshot::class => 'litellm_spend_snapshots',
            // ENG-913: one row per stage per run — 18 stages × every subject × every
            // tenant. The watcher reads the last hour and the digest the last day, so
            // nothing needs a long tail. Added HERE rather than as a new scheduled
            // command: another daemon is another thing that can silently stop.
        ];

        $totalDeleted = 0;

        foreach ($targets as $model => $label) {
            $count = $model::where('created_at', '<', $cutoff)->count();

            if ($count === 0) {
                $this->line("  {$label}: 0 rows older than cutoff");

                continue;
            }

            if ($dryRun) {
                $this->line("  {$label}: would delete {$count} row(s)");

                continue;
            }

            $deleted = $this->deleteInChunks($model, $cutoff);
            $totalDeleted += $deleted;
            $this->line("  {$label}: deleted {$deleted} row(s)");
        }

        if (! $dryRun) {
            $this->info("Pruned {$totalDeleted} row(s) total.");
        }

        return self::SUCCESS;
    }

    /**
     * Delete in bounded batches rather than one statement. A first run against a
     * table that has never been pruned can face over a million rows (ENG-920
     * found 1,172,384 in litellm_spend_snapshots), and a single DELETE that size
     * holds locks long enough to be its own incident.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function deleteInChunks(string $model, \Illuminate\Support\Carbon $cutoff): int
    {
        $deleted = 0;

        do {
            $batch = $model::where('created_at', '<', $cutoff)
                ->limit(self::DELETE_CHUNK)
                ->delete();

            $deleted += $batch;
        } while ($batch > 0);

        return $deleted;
    }
}
