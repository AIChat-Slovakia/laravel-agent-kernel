<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Side-effect declaration for SDK tools (ADR-0024 §4): the retry policy may
 * only re-run a failed turn if it executed ZERO side-effecting tools —
 * otherwise it dead-letters. Tools that don't implement this contract are
 * treated as side-effecting (the safe default).
 */
interface DeclaresSideEffects
{
    public function hasSideEffects(): bool;
}
