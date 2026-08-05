<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CronJob;
use App\Services\Agent\CronScheduler;
use App\Services\Agent\ScheduledTurnDispatcher;
use Illuminate\Console\Command;

/**
 * The platform-side cron tick (ENG-616, scheduled every minute). For the laravel
 * cohort the CronJob row IS the schedule, so this command is what actually fires
 * it: select the due, enabled rows, dispatch one background AgentTurnJob each
 * (origin `cron`), and advance next_run_at to the following occurrence.
 *
 * Fires once per due tick — advancing next_run_at immediately means the same
 * occurrence is not re-selected on the next sweep, and AgentTurnJob's
 * idempotency key (keyed to the tick) collapses any overlap. Overlap with an
 * in-flight turn is handled inside AgentTurnJob via the ENG-597 background lock,
 * which retries then skips; the schedule is not blocked waiting on it.
 *
 * The VM cohort is untouched — its schedule still lives on the gateway.
 */
final class DispatchScheduledAgentTurns extends Command
{
    protected $signature = 'agents:dispatch-scheduled-turns';

    protected $description = 'Dispatch due laravel-cohort cron rows as background agent turns';

    public function handle(CronScheduler $scheduler, ScheduledTurnDispatcher $dispatcher): int
    {
        $now = now();
        $fired = 0;

        CronJob::query()
            ->where('enabled', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->whereHas('aiEmployee', fn ($q) => $q->where('runtime', 'laravel'))
            ->each(function (CronJob $job) use ($scheduler, $dispatcher, $now, &$fired): void {
                $dispatcher->dispatchDue($job);

                // Advance to the next occurrence so this tick is not re-selected.
                // A one-shot `at` with no future occurrence is disabled instead.
                // An interval ('every') job advances by WHOLE intervals from the
                // fire that just ran, not `now + Δ`, so a late tick can't drift the
                // anchored slot (biweekly stays on its Tue-16:00 — {@see everyAnchor}).
                $kind = (string) $job->schedule_kind;
                $next = $kind === 'every' && $job->next_run_at !== null
                    ? $scheduler->advanceEveryPastNow((string) $job->schedule_expr, $job->next_run_at, $now)
                    : null;
                $next ??= $scheduler->nextRunAt($kind, (string) $job->schedule_expr, $job->schedule_tz);
                if ($next === null) {
                    $job->forceFill(['enabled' => false])->save();
                } else {
                    $job->forceFill(['next_run_at' => $next])->save();
                }

                $fired++;
            });

        $this->info("Dispatched {$fired} scheduled turn(s).");

        return self::SUCCESS;
    }
}
