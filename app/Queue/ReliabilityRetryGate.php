<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Throwable;

/**
 * Enforces ADR-0041 §D's composition rule — **auto-retry only if the exception is
 * transient AND the job is idempotent** — for every {@see HasReliabilityProfile}
 * job, in one place.
 *
 * Without this the rule was decorative: `Reliable::shouldRetry()` existed and was
 * unit-tested, but nothing called it, so Laravel kept honouring each job's raw
 * `$tries`. Jobs that declare `Idempotency::AtMostOnce` and carry `$tries > 1`
 * (ProvisionEmployee, the Telegram/Loops/Slack senders, the billing suspend/resume
 * pair) were re-running blindly on any failure — exactly the duplicated external
 * effect the declaration is supposed to forbid. Same class of defect as the
 * `viaConnection()`/`viaQueue()` false-green in Build 1: a seam that reads as wired
 * but never executes.
 *
 * Registered ONCE via `Bus::pipeThrough()`, which wraps queued execution for every
 * job (`CallQueuedHandler` → `Dispatcher::dispatchNow` → the bus pipeline). It has
 * to be a bus pipe rather than the `middleware()` hook ADR §D sketched: `Reliable`
 * is composed alongside `HasLogContext` and `MeasuredFirstPlanJob`, which already
 * define `middleware()`, and a second trait declaring it is a fatal conflict.
 *
 * **Fail, then rethrow** — both halves matter:
 *  - `fail()` marks + deletes the job, and `Worker::handleJobException` only
 *    releases for a retry when the job is neither deleted, released, nor failed —
 *    so failing here is what actually suppresses the retry.
 *  - rethrowing keeps the exception on its normal path (the worker logs it and
 *    raises its events; a `sync` connection still surfaces it to the caller).
 *    Swallowing it would silently hide errors under the sync driver the test suite
 *    runs several lanes on.
 */
final class ReliabilityRetryGate
{
    public function handle(object $command, Closure $next): mixed
    {
        if (! $command instanceof HasReliabilityProfile) {
            return $next($command);
        }

        try {
            return $next($command);
        } catch (Throwable $e) {
            // Poison, or a non-idempotent job that may already have mutated
            // something: dead-letter now for human replay instead of re-running.
            // `fail()` is a no-op when no queue job is attached (a plain
            // dispatchSync outside a worker), which leaves that path unchanged.
            if (! $command->shouldRetry($e) && method_exists($command, 'fail')) {
                $command->fail($e);
            }

            throw $e;
        }
    }
}
