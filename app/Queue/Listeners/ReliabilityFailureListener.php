<?php

declare(strict_types=1);

namespace App\Queue\Listeners;

use App\Queue\HasReliabilityProfile;
use App\Queue\Tier;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one global job-failure sink (ADR-0041 §D). Laravel already dead-letters
 * every failed job into failed_jobs; this listener adds tier-severity logging on
 * top, in one place instead of a per-job failed() copy in every job class (those
 * shrink to domain-state cleanup only).
 *
 * A job's reliability tier drives log level:
 *
 *   - critical    → error
 *   - standard    → warning
 *   - best-effort → info
 *
 * A job that declares no reliability profile is treated as standard, so nothing
 * fails silently.
 *
 * ## Where the alerting went
 *
 * Upstream, each failure also fanned out to an operator-alert registry that paged
 * on critical/standard, digested best-effort, and watched for several *distinct*
 * job classes failing together (a burst detector — the one thing a trickle of
 * individual failures cannot say). None of that ships here: it was welded to a
 * single vendor transport.
 *
 * This listener is the seam to rebuild it on. `report()` is the single choke point
 * every failure passes through, so an alert sink goes there and nowhere else — and
 * `Tier` already carries the severity such a sink needs. The log line stays
 * regardless: it is the forensic trail, and an alert without one is a notification
 * you cannot investigate.
 */
final class ReliabilityFailureListener
{
    public function handle(JobFailed $event): void
    {
        $command = $this->resolveCommand($event);
        $tier = $command instanceof HasReliabilityProfile
            ? $command->reliabilityTier()
            : Tier::Standard;

        $this->report($tier, $event->job->resolveName(), $event->exception);
    }

    public function report(Tier $tier, string $jobClass, Throwable $e): void
    {
        $context = [
            'job' => $jobClass,
            'tier' => $tier->value,
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ];

        match ($tier) {
            Tier::Critical => Log::error('job_failed', $context),
            Tier::Standard => Log::warning('job_failed', $context),
            Tier::BestEffort => Log::info('job_failed', $context),
        };
    }

    private function resolveCommand(JobFailed $event): ?object
    {
        $payload = $event->job->payload();
        $serialized = $payload['data']['command'] ?? null;

        if (! is_string($serialized)) {
            return null;
        }

        try {
            $command = unserialize($serialized);
        } catch (Throwable) {
            return null;
        }

        return is_object($command) ? $command : null;
    }
}
