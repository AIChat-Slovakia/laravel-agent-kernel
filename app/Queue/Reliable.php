<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Shared reliability machinery for a HasReliabilityProfile job (ADR-0041 §D):
 * the central transient classifier (facet A), the retry-composition rule, and
 * a jittered exponential backoff. Makes $tries/$backoff overrides rather than
 * per-job hand-tuning.
 *
 * The trait deliberately does not declare reliabilityTier()/idempotency() —
 * those stay required on the interface so every job declares them explicitly
 * (no silent default, ENG-818).
 *
 * @phpstan-require-implements HasReliabilityProfile
 */
trait Reliable
{
    use DetectsLostConnections;

    /**
     * The central transient allowlist (ADR-0041 §D, facet A): timeouts,
     * connection loss, HTTP 429/5xx, and DB deadlocks are safe to auto-retry.
     * Anything else is poison and dead-letters immediately.
     *
     * **Classified over the whole cause chain, not just the exception thrown**
     * (ENG-1003). Eight services in `app/` catch a transport failure and rethrow
     * their own type so callers can tell "the call did not happen" from "the reply
     * was unusable" — `LlmProxyService` → `LlmProxyUnreachableException`,
     * `LiteLlmKeyService` → `LiteLlmKeyException`, and so on. Reading only the
     * outermost type meant the single most transient failure in the system, a proxy
     * connect/read timeout, classified as **poison**: the exact inverse of what this
     * allowlist says about it. The wrapper is a presentation choice; *why the job
     * failed* is the root cause, so that is what gets classified.
     *
     * ⚠️ **The walk is only half the rule, and on its own it would have been inert
     * for 9 of the 12 wrap sites** — they threw the message and dropped the cause.
     * The other half is the invariant that every site in `app/` catching a transport
     * failure passes it on as `previous`, enforced by
     * {@see \Tests\Unit\Queue\TransientClassificationSeamsTest} rather than left as
     * a convention, because a dropped cause fails silently in the direction that
     * disables this method.
     */
    public function isTransient(Throwable $e): bool
    {
        foreach ($this->causeChain($e) as $cause) {
            if ($this->isTransientCause($cause)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An exception and every cause behind it, outermost first.
     *
     * The revisit guard is an exact bound rather than a depth cap: a chain is fixed
     * at construction time so it cannot cycle today, and a number that merely
     * happens to be big enough is the kind of guard that stops being true without
     * anything failing.
     *
     * @return list<Throwable>
     */
    private function causeChain(Throwable $e): array
    {
        $chain = [];
        $seen = [];

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $id = spl_object_id($cause);
            if (isset($seen[$id])) {
                break;
            }

            $seen[$id] = true;
            $chain[] = $cause;
        }

        return $chain;
    }

    /**
     * The allowlist itself, applied to one exception in isolation.
     */
    private function isTransientCause(Throwable $e): bool
    {
        if ((new ConcurrencyErrorDetector)->causedByConcurrencyError($e)) {
            return true;
        }

        if ($this->causedByLostConnection($e)) {
            return true;
        }

        // HTTP client connect/read timeouts.
        if ($e instanceof ConnectionException) {
            return true;
        }

        // HTTP responses: retry rate-limits and server errors, never 4xx client
        // errors (a 400/404 will fail identically on replay).
        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 429 || ($status >= 500 && $status <= 599);
        }

        return false;
    }

    /**
     * The composition rule (ADR-0041 §D): auto-retry only when the failure is
     * transient AND the job is idempotent. A non-idempotent job that fails
     * after its first mutation must dead-letter for human replay, never re-run
     * blindly.
     */
    public function shouldRetry(Throwable $e): bool
    {
        return $this->isTransient($e) && $this->idempotency() === Idempotency::Idempotent;
    }

    /**
     * Jittered exponential backoff (ADR-0041 §D). Exponential base [10, 30, 90]
     * seconds spreads retries over ~2 minutes (suits API 429s); full-jitter
     * adds 0–25% so a fleet of jobs failing together doesn't retry in lockstep.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_map(
            static fn (int $base): int => $base + random_int(0, (int) ceil($base * 0.25)),
            [10, 30, 90],
        );
    }
}
