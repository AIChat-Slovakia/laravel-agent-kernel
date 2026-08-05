<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

/**
 * The per-turn web-search budget (ADR-0024 §39, PRD Pinned defaults: 5/turn):
 * a turn-scoped counter the runner resets at turn start, separate from the
 * fetch budget ([[WebFetchBudget]]).
 */
final class WebSearchBudget
{
    private int $used = 0;

    public function reset(): void
    {
        $this->used = 0;
    }

    public function used(): int
    {
        return $this->used;
    }

    public function remaining(): int
    {
        return max(0, (int) config('agents.web.search_budget') - $this->used);
    }

    public function exhausted(): bool
    {
        return $this->remaining() <= 0;
    }

    public function consume(): void
    {
        $this->used++;
    }
}
