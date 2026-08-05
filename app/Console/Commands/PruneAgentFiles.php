<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AiEmployee;
use App\Services\Agent\AgentFileStore;
use Illuminate\Console\Command;

/**
 * Prune chat files (inbound uploads + agent-produced downloads) on the
 * object-storage disk past the retention window (ADR-0024 §23, Pinned
 * defaults: 90 days). Laravel-cohort agents only — the VM cohort's files live
 * on the VM and age out with it.
 */
final class PruneAgentFiles extends Command
{
    protected $signature = 'app:prune-agent-files
                            {--days= : Override the retention window (default agents.files.retention_days)}';

    protected $description = 'Delete laravel-cohort chat files older than the retention window from the storage disk';

    public function handle(AgentFileStore $files): int
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : null;
        $total = 0;

        AiEmployee::query()->where('runtime', 'laravel')->each(function (AiEmployee $employee) use ($files, $days, &$total): void {
            $removed = $files->prune($employee, $days);
            if ($removed > 0) {
                $this->line("  employee {$employee->id}: pruned {$removed} file(s)");
            }
            $total += $removed;
        });

        $this->info("Pruned {$total} file(s) total.");

        return self::SUCCESS;
    }
}
