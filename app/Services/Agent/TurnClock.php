<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * The in-flight turn's wall-clock budget, shared scoped-per-request/job so
 * nested work (run_subtask children, ADR-0024 §6) inherits the PARENT's
 * remaining time instead of getting a fresh ceiling.
 */
final class TurnClock
{
    private ?float $deadline = null;

    public function startTurn(float $deadline): void
    {
        $this->deadline = $deadline;
    }

    public function deadline(): ?float
    {
        return $this->deadline;
    }

    public function remainingSeconds(): ?float
    {
        return $this->deadline === null ? null : $this->deadline - microtime(true);
    }

    public function expired(): bool
    {
        return $this->deadline !== null && microtime(true) > $this->deadline;
    }
}
