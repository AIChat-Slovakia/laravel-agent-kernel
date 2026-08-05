<?php

declare(strict_types=1);

namespace App\Services\Billing;

/**
 * Prices a turn's {@see TurnUsage} in USD from the `billing.model_pricing`
 * table (ENG-619, ADR-0024 §25) — the in-process equivalent of what the VM's
 * `openclaw gateway usage-cost` used to compute. Cached input and reasoning
 * output are billed at their own tiers so the amount matches the provider
 * invoice the LiteLLM proxy reconciles against.
 */
final class TokenCostCalculator
{
    public function costUsd(TurnUsage $usage): float
    {
        $rates = $this->ratesFor($usage->model);

        $cost = $usage->inputTokens / 1_000_000 * (float) $rates['input']
            + $usage->cacheReadTokens / 1_000_000 * (float) $rates['cache_read']
            + $usage->cacheWriteTokens / 1_000_000 * (float) $rates['cache_write']
            + $usage->totalOutputTokens() / 1_000_000 * (float) $rates['output'];

        return round($cost, 6);
    }

    /**
     * The per-million rates for a model, falling back to `default`. The
     * `litellm/` provider prefix is stripped so the config key is the bare
     * model id. Missing tiers default to 0 so a partial override never errors.
     *
     * @return array{input: float|int, output: float|int, cache_read: float|int, cache_write: float|int}
     */
    private function ratesFor(string $model): array
    {
        /** @var array<string, array<string, float|int>> $table */
        $table = (array) config('billing.model_pricing', []);
        $key = str_contains($model, '/') ? (string) substr(strrchr($model, '/') ?: '', 1) : $model;
        $key = strtolower($key);

        $rates = $table[$key] ?? $table['default'] ?? [];

        return [
            'input' => $rates['input'] ?? 0,
            'output' => $rates['output'] ?? 0,
            'cache_read' => $rates['cache_read'] ?? 0,
            'cache_write' => $rates['cache_write'] ?? 0,
        ];
    }
}
