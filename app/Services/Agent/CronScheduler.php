<?php

declare(strict_types=1);

namespace App\Services\Agent;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Cron\CronExpression;

/**
 * Computes the next fire time for a laravel-cohort cron schedule (ENG-616).
 *
 * For the laravel cohort the `CronJob` row IS the schedule, so `next_run_at`
 * has to be derived in PHP — the VM used to read it back from the gateway's
 * `state.nextRunAtMs`. Three schedule kinds, matching the stored `schedule_kind`
 * / `schedule_expr` columns:
 *   - `cron`  — a 5-field cron expression, evaluated in `schedule_tz`.
 *   - `every` — a duration string (`30m`, `2h`, `1d`, `45s`): next = after + Δ.
 *   - `at`    — a one-shot ISO/parseable datetime; null once it is in the past.
 *
 * Every result is normalised to UTC (the column's storage zone).
 */
final class CronScheduler
{
    public function nextRunAt(string $kind, string $expr, ?string $tz, ?CarbonInterface $after = null): ?CarbonImmutable
    {
        $after = $after !== null ? CarbonImmutable::instance($after) : CarbonImmutable::now();
        $zone = ($tz !== null && $tz !== '') ? $tz : 'UTC';

        return match ($kind) {
            'cron' => $this->fromCron($expr, $zone, $after),
            'every' => $after->addSeconds($this->durationSeconds($expr)),
            'at' => $this->fromAt($expr, $zone, $after),
            default => null,
        };
    }

    private function fromCron(string $expr, string $zone, CarbonImmutable $after): CarbonImmutable
    {
        $next = (new CronExpression($expr))->getNextRunDate($after, 0, false, $zone);

        return CarbonImmutable::instance($next)->utc();
    }

    private function fromAt(string $expr, string $zone, CarbonImmutable $after): ?CarbonImmutable
    {
        $at = CarbonImmutable::parse($expr, $zone);

        return $at->greaterThan($after) ? $at->utc() : null;
    }

    /**
     * The next fire strictly after `$now` for an interval ('every') schedule
     * whose previous fire was `$from`, advancing by WHOLE intervals so the slot
     * (time-of-day / weekday) is preserved even across a late or missed tick.
     *
     * The plain `every` rule ({@see nextRunAt()}) is `after + Δ` off *now*, which
     * lets the anchored slot drift permanently whenever a tick is processed late.
     * Stepping from the previous fire instead keeps a biweekly job on its Tue-16:00
     * slot regardless of when the sweep actually runs. Returns null for a
     * non-positive interval (malformed expr) so callers can fall back.
     */
    public function advanceEveryPastNow(string $expr, CarbonInterface $from, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        $step = $this->durationSeconds($expr);
        if ($step <= 0) {
            return null;
        }

        $from = CarbonImmutable::instance($from);
        $now = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        if ($from->greaterThan($now)) {
            return $from; // already in the future — nothing to advance
        }

        $behind = $now->getTimestamp() - $from->getTimestamp();

        return $from->addSeconds((intdiv($behind, $step) + 1) * $step);
    }

    /**
     * Parse a duration string (`45s`, `30m`, `2h`, `1d`) into seconds. A bare
     * integer is treated as minutes (the dashboard's every_minutes builder).
     */
    private function durationSeconds(string $expr): int
    {
        $expr = trim($expr);
        if (preg_match('/^(\d+)\s*([smhd]?)$/i', $expr, $m) !== 1) {
            return 0;
        }

        $n = (int) $m[1];

        return match (strtolower($m[2])) {
            's' => $n,
            'h' => $n * 3600,
            'd' => $n * 86400,
            default => $n * 60, // 'm' or bare integer → minutes
        };
    }
}
