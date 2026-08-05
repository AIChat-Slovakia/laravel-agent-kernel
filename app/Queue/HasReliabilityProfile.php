<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * A queued job declares its reliability profile through this interface
 * (ADR-0041 §D). Both facets are required methods with no trait default, so
 * "declare tier + idempotency" is a compile-time requirement — there is no
 * silent default (ENG-818). The CI arch-test asserts every ShouldQueue job
 * implements this.
 *
 * The Reliable trait supplies the shared machinery (transient classifier,
 * jittered backoff, the retry-composition rule) on top of these declarations.
 */
interface HasReliabilityProfile
{
    public function reliabilityTier(): Tier;

    public function idempotency(): Idempotency;

    /**
     * The composition rule — transient AND idempotent (ADR-0041 §D). Part of the
     * contract, not just a trait helper, because {@see ReliabilityRetryGate} is
     * what actually enforces it and must be able to ask any profiled job.
     * `Reliable` supplies the implementation.
     */
    public function shouldRetry(\Throwable $e): bool;
}
