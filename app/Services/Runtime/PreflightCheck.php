<?php

declare(strict_types=1);

namespace App\Services\Runtime;

/**
 * ENG-578: one runtime-infra precondition result. A FAIL is a hard blocker (the
 * runtime cannot serve the laravel cohort without it); a WARN is a soft/cutover
 * note (e.g. records not yet pointed at the agents DB) that does not fail the
 * pre-flight.
 */
final readonly class PreflightCheck
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const WARN = 'warn';

    public function __construct(
        public string $key,
        public string $label,
        public string $status,
        public string $detail,
    ) {}

    public function isFailure(): bool
    {
        return $this->status === self::FAIL;
    }
}
