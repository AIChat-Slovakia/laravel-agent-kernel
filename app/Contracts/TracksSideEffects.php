<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A turn producer that can report whether its last turn observed a
 * side-effecting tool (ADR-0024 §4): the input to the queued-turn retry
 * policy — auto-retry only when nothing irreversible may have happened.
 */
interface TracksSideEffects
{
    public function lastTurnHadSideEffects(): bool;
}
