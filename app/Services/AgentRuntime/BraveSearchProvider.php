<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

use App\Services\AgentRuntime\Contracts\WebSearchProvider;
use Illuminate\Support\Facades\Http;

/**
 * Brave Search API backend (ADR-0024 §39) — the Laravel-native web_search
 * default (agents.web.search_provider). A direct search API: honors count and
 * freshness/date filters natively, no LLM round-trip. Maps Brave's
 * `web.results[]` to the tool's {title, url, snippet} contract.
 */
final class BraveSearchProvider implements WebSearchProvider
{
    public function isConfigured(): bool
    {
        return is_string(config('agents.web.brave.key')) && config('agents.web.brave.key') !== '';
    }

    public function search(string $query, int $count, array $opts = []): array
    {
        $params = ['q' => $query, 'count' => $count];
        if (($freshness = $opts['freshness'] ?? null) !== null && $freshness !== '') {
            $params['freshness'] = $freshness;
        }
        // Brave expects a freshness range as YYYY-MM-DDtoYYYY-MM-DD.
        $after = $opts['date_after'] ?? null;
        $before = $opts['date_before'] ?? null;
        if (($after !== null && $after !== '') || ($before !== null && $before !== '')) {
            $params['freshness'] = ($after ?: '').'to'.($before ?: '');
        }

        $response = Http::withHeaders([
            'X-Subscription-Token' => (string) config('agents.web.brave.key'),
            'Accept' => 'application/json',
        ])->timeout((int) config('agents.web.fetch_timeout_seconds'))
            ->get((string) config('agents.web.brave.endpoint'), $params);

        if ($response->failed()) {
            throw new \RuntimeException('Brave search failed ('.$response->status().').');
        }

        $results = [];
        foreach ((array) $response->json('web.results', []) as $hit) {
            if (! is_array($hit) || ! is_string($hit['url'] ?? null)) {
                continue;
            }
            $results[] = [
                'title' => (string) ($hit['title'] ?? ''),
                'url' => (string) $hit['url'],
                'snippet' => (string) ($hit['description'] ?? ''),
            ];
        }

        return $results;
    }
}
