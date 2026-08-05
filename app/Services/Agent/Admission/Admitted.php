<?php

declare(strict_types=1);

namespace App\Services\Agent\Admission;

/**
 * The turn may run now: it holds a Permit for its per-agent + global band slots
 * (ADR-0041 §C).
 */
final class Admitted implements AdmissionResult
{
    public function __construct(public readonly Permit $permit) {}
}
