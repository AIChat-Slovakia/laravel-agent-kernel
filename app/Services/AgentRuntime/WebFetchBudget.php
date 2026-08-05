<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

/**
 * The per-turn open-web fetch budget (ADR-0024 §39, TOOLS.md governance): a
 * turn-scoped counter the runner resets at turn start. Only direct open-web
 * fetches count — internal/platform-proxied calls do not. Bound scoped so a
 * chat request / queued job gets its own fresh budget.
 */
final class WebFetchBudget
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
        return max(0, (int) config('agents.web.fetch_budget') - $this->used);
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
