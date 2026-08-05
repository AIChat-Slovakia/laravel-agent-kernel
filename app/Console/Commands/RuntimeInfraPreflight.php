<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Runtime\PreflightCheck;
use App\Services\Runtime\RuntimePreflight;
use Illuminate\Console\Command;

/**
 * ENG-578 (ADR-0024 §30, PRD Phase 0): verify the runtime-infra preconditions in
 * one shot. Prints a status table and exits non-zero if any HARD precondition
 * (agents Postgres + pgvector, Redis + phpredis, the agents queue, the files
 * disk, the web-search key for the selected provider) is unmet. WARN rows are cutover/ops notes and do not fail.
 *
 * This is the reproducible verification the ENG-578 checklist asks to paste —
 * run it on a Forge tinker/SSH session once the infra is provisioned.
 */
final class RuntimeInfraPreflight extends Command
{
    protected $signature = 'agents:infra-preflight
        {--probe : Also make live external calls (e.g. a real web_search via the selected provider)}';

    protected $description = 'Verify the Laravel-runtime infra preconditions (ENG-578); non-zero exit if any hard check fails';

    public function handle(RuntimePreflight $preflight): int
    {
        $checks = $preflight->all((bool) $this->option('probe'));

        $glyph = [
            PreflightCheck::PASS => '<fg=green>PASS</>',
            PreflightCheck::WARN => '<fg=yellow>WARN</>',
            PreflightCheck::FAIL => '<fg=red>FAIL</>',
        ];

        $rows = [];
        foreach ($checks as $check) {
            $rows[] = [$glyph[$check->status] ?? $check->status, $check->label, $check->detail];
        }
        $this->table(['', 'Precondition', 'Detail'], $rows);

        $failures = array_filter($checks, fn (PreflightCheck $c): bool => $c->isFailure());
        if ($failures !== []) {
            $this->error(count($failures).' hard precondition(s) unmet — the Laravel runtime is not ready:');
            foreach ($failures as $check) {
                $this->line("  - {$check->label}: {$check->detail}");
            }

            return self::FAILURE;
        }

        $warns = array_filter($checks, fn (PreflightCheck $c): bool => $c->status === PreflightCheck::WARN);
        $this->info('All hard preconditions met.'.($warns !== [] ? ' ('.count($warns).' warning(s) above — review before GA.)' : ''));

        return self::SUCCESS;
    }
}
