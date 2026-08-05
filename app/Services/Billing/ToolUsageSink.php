<?php

declare(strict_types=1);

namespace App\Services\Billing;

/**
 * Request-scoped accumulator for metered tool-backend usage.
 *
 * A tool's API client pushes usage here as it runs, and AgentToolService drains it
 * after each tool call and writes the total onto the call's audit row. This
 * decouples "a paid backend call happened" from "the tool returned a billing key
 * in its result".
 *
 * That decoupling is the whole point, and it was learned the hard way: an
 * orchestrating tool that fans out to two others builds its own result envelope,
 * and in doing so silently drops whatever billing metadata its sub-tools tried to
 * return. Usage threaded up through return values goes missing exactly when a call
 * is expensive — the nested case. A sink the clients write to directly cannot be
 * dropped by an intermediate envelope.
 *
 * Bound as a singleton. AgentToolService resets it at the START of every tool call,
 * so a plain singleton is safe under both PHP-FPM (process per request) and Octane
 * (one request per worker at a time), and stray usage from a non-tool code path is
 * discarded at the next tool call rather than mis-attributed to it.
 */
final class ToolUsageSink
{
    /** @var list<array{source: string, units: int, usd: float, meta: array<string, mixed>}> */
    private array $entries = [];

    public function reset(): void
    {
        $this->entries = [];
    }

    /**
     * Record one metered backend call.
     *
     * @param  string  $source  the backend that was paid, e.g. 'acme-api'
     * @param  int  $units  how many billable units (calls, rows, runs)
     * @param  float  $usd  known cost, or 0.0 when the backend doesn't report one
     * @param  array<string, mixed>  $meta  anything the audit row should carry (ids, status)
     */
    public function record(string $source, int $units = 1, float $usd = 0.0, array $meta = []): void
    {
        if ($source === '' || $units < 1) {
            return;
        }

        $this->entries[] = [
            'source' => $source,
            'units' => $units,
            'usd' => $usd,
            'meta' => $meta,
        ];
    }

    /** @return list<array{source: string, units: int, usd: float, meta: array<string, mixed>}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** Total known spend across this call's metered backends — for the audit column. */
    public function totalUsd(): float
    {
        return round(array_sum(array_map(static fn (array $e): float => $e['usd'], $this->entries)), 6);
    }

    /** Total billable units across this call, whether or not any cost was reported. */
    public function totalUnits(): int
    {
        return array_sum(array_map(static fn (array $e): int => $e['units'], $this->entries));
    }
}
