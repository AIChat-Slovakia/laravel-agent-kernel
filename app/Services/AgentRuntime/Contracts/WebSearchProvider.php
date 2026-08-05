<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Contracts;

/**
 * The pluggable web-search backend (ADR-0024 §39). Brave is the shipped
 * default; swapping providers is a container binding, so the tool contract and
 * tests never change.
 */
interface WebSearchProvider
{
    /**
     * Run a search and return normalised hits.
     *
     * @param  array{freshness?: string|null, date_after?: string|null, date_before?: string|null}  $opts
     * @return list<array{title: string, url: string, snippet: string}>
     */
    public function search(string $query, int $count, array $opts = []): array;

    /** Whether the provider is configured (has its credentials). */
    public function isConfigured(): bool;
}
