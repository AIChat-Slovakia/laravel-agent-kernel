<?php

declare(strict_types=1);

namespace App\Services\Billing;

use Laravel\Ai\Responses\Data\Usage;

/**
 * The token accounting for one completed agent turn (ENG-619, ADR-0024 §25).
 *
 * For the laravel cohort every turn returns real token counts on its
 * laravel/ai StreamEnd usage — the authoritative billing source, replacing the
 * VM `report-usage.sh` / LiteLLM `/key/info` reconciliation. `callCount` is the
 * number of LLM calls (steps) in the turn; the token fields are the accumulated
 * usage across all of them, kept split so the cost calculator can price cached
 * vs fresh input and reasoning output at their own rates.
 */
final class TurnUsage
{
    public function __construct(
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $cacheReadTokens,
        public readonly int $cacheWriteTokens,
        public readonly int $reasoningTokens,
        public readonly int $callCount,
        public readonly string $model,
    ) {}

    /**
     * Build from an accumulated laravel/ai {@see Usage} (the single per-turn
     * StreamEnd payload) plus the observed call count and resolved model.
     */
    public static function fromSdkUsage(Usage $usage, int $callCount, string $model): self
    {
        return new self(
            inputTokens: $usage->promptTokens,
            outputTokens: $usage->completionTokens,
            cacheReadTokens: $usage->cacheReadInputTokens,
            cacheWriteTokens: $usage->cacheWriteInputTokens,
            reasoningTokens: $usage->reasoningTokens,
            callCount: $callCount,
            model: $model,
        );
    }

    /** Total billable input tokens (fresh + both cache tiers). */
    public function totalInputTokens(): int
    {
        return $this->inputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }

    /** Total output tokens (completion includes reasoning for most providers). */
    public function totalOutputTokens(): int
    {
        return $this->outputTokens + $this->reasoningTokens;
    }

    /** Nothing was spent — no call ran, or the producer reported no usage. */
    public function isEmpty(): bool
    {
        return $this->callCount === 0
            && ($this->inputTokens + $this->outputTokens + $this->cacheReadTokens
                + $this->cacheWriteTokens + $this->reasoningTokens) === 0;
    }
}
