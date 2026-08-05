<?php

declare(strict_types=1);

namespace App\Services\Agent\Admission;

/**
 * The turn cannot run yet (ADR-0041 §C) — the worker stamps the row `waiting`
 * with this reason and releases the job back to the queue to retry. The reason
 * is the "waiting for your agent" UI's explanation; there is no `position` in
 * v1 (ENG-816).
 */
final class Wait implements AdmissionResult
{
    public function __construct(public readonly WaitReason $reason) {}
}
