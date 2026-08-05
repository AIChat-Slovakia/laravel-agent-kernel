<?php

declare(strict_types=1);

use App\Jobs\ReconcileLiteLlmSpend;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Requires the Laravel scheduler to be running (`php artisan schedule:work` in
| development, a per-minute cron in production). Nothing below is optional
| decoration — read the notes.
|
*/

/*
 * Settle streaming chat turns stranded by a web-tier death — a deploy, an OOM, a
 * killed worker — into failed/interrupted so the UI offers a retry (ADR-0024 §3).
 *
 * ⚠️ Without this, a turn whose producer died stays `streaming` FOREVER. The UI
 * treats that status as live and waits on it, so the user sits in front of a spinner
 * for a turn no process is running. Nothing else closes those rows.
 */
Schedule::command('chat:reap-stale-turns')->everyMinute()->withoutOverlapping();

/*
 * The cron tick: fire due CronJob rows as background agent turns. The row IS the
 * schedule, so this command is what makes a scheduled agent turn happen at all — on
 * a host where the scheduler isn't running, scheduled turns silently never fire and
 * the jobs page still shows them as enabled.
 */
Schedule::command('agents:dispatch-scheduled-turns')->everyMinute()->withoutOverlapping();

/*
 * Is there capacity to admit turns? Reads the same lane depth and worker health that
 * TurnAdmission decides against.
 */
Schedule::command('agents:check-capacity')->everyFiveMinutes()->withoutOverlapping();

/*
 * Are the external binaries the runtime shells out to actually present and runnable?
 *
 * Shaped as a preflight assertion rather than an inferred failure rate, and that
 * choice was earned: upstream, a missing binary made every video teardown fail a
 * swallowed 422 duration gate — nothing in failed_jobs, no statistics to infer from.
 * It stayed invisible until a human noticed the feature had never once worked.
 * Hourly is plenty; a binary does not vanish often.
 */
Schedule::command('agents:check-binaries')->hourly()->withoutOverlapping();

// Prune the agent telemetry tables to their retention window.
Schedule::command('app:prune-agent-logs')->dailyAt('03:00');

// Prune chat files (uploads + downloads) to the 90-day window (ADR-0024 §23).
Schedule::command('app:prune-agent-files')->dailyAt('03:15');

/*
 * Audit LiteLLM proxy spend against the local usage ledger. Daily is enough: this
 * job debits nothing and gates nothing — per-turn usage is recorded in-process by
 * ChatTurnRunner through the TurnBiller.
 *
 * ⚠️ Do not tighten this cadence without a reason you can state out loud. Upstream it
 * ran every MINUTE, justified by a comment claiming the proxy was the source of truth
 * for credit debits and needed ~60s freshness. That comment described code which had
 * already been deleted. The cadence it justified emitted ~20,000 log records a day
 * and exhausted the observability vendor's quota for 23 days.
 */
Schedule::job(new ReconcileLiteLlmSpend)->dailyAt('04:00')->withoutOverlapping();
