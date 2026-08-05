<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

use App\Services\AgentRuntime\Contracts\WebSearchProvider;
use Illuminate\Support\Facades\Http;

/**
 * Gemini (Google Search grounding) web_search backend — ENG-578 option B.
 * Reuses the platform GEMINI_API_KEY for parity with the OpenClaw agent path,
 * so there is no new search vendor. A single grounded `generateContent` call
 * exposes its sources in `groundingMetadata.groundingChunks[]`; we map each
 * chunk's `web.{uri,title}` to the tool's {title, url, snippet} contract.
 */
final class GeminiSearchProvider implements WebSearchProvider
{
    public function isConfigured(): bool
    {
        return is_string(config('agents.web.gemini.key')) && config('agents.web.gemini.key') !== '';
    }

    public function search(string $query, int $count, array $opts = []): array
    {
        $response = Http::withHeaders(['x-goog-api-key' => (string) config('agents.web.gemini.key')])
            ->timeout((int) config('agents.web.fetch_timeout_seconds'))
            ->post($this->endpoint(), [
                'contents' => [['parts' => [['text' => $this->applyDateOpts($query, $opts)]]]],
                'tools' => [['google_search' => (object) []]],
            ]);

        if ($response->failed()) {
            throw new \RuntimeException('Gemini search failed ('.$response->status().').');
        }

        $meta = (array) $response->json('candidates.0.groundingMetadata', []);
        $chunks = (array) ($meta['groundingChunks'] ?? []);
        $snippets = $this->snippetsByChunk((array) ($meta['groundingSupports'] ?? []));

        $results = [];
        foreach ($chunks as $index => $chunk) {
            $web = is_array($chunk) ? ($chunk['web'] ?? null) : null;
            if (! is_array($web) || ! is_string($web['uri'] ?? null)) {
                continue;
            }
            $results[] = [
                'title' => (string) ($web['title'] ?? ''),
                'url' => (string) $web['uri'],
                'snippet' => $snippets[$index] ?? '',
            ];
            // Grounding has no result-count knob; cap client-side so the tool's
            // `count` still bounds what the agent sees.
            if (count($results) >= $count) {
                break;
            }
        }

        return $results;
    }

    /**
     * Google Search grounding has no native date/freshness parameter, so fold
     * the tool's freshness/date_after/date_before into the query as Google
     * search operators (`after:`/`before:`) — best-effort, since grounding runs
     * real Google searches that honor them. Contrast with BraveSearchProvider,
     * which passes these to the API directly. `freshness` maps to an `after:`
     * date relative to now(); an explicit `date_after` takes precedence.
     *
     * @param  array{freshness?: string|null, date_after?: string|null, date_before?: string|null}  $opts
     */
    private function applyDateOpts(string $query, array $opts): string
    {
        $after = $this->nonEmpty($opts['date_after'] ?? null);
        if ($after === null) {
            $after = $this->freshnessToAfter($this->nonEmpty($opts['freshness'] ?? null));
        }
        $before = $this->nonEmpty($opts['date_before'] ?? null);

        $operators = [];
        if ($after !== null) {
            $operators[] = 'after:'.$after;
        }
        if ($before !== null) {
            $operators[] = 'before:'.$before;
        }

        return $operators === [] ? $query : $query.' '.implode(' ', $operators);
    }

    /** Map a freshness window (day|week|month|year) to a YYYY-MM-DD lower bound. */
    private function freshnessToAfter(?string $freshness): ?string
    {
        return match ($freshness) {
            'day' => now()->subDay()->format('Y-m-d'),
            'week' => now()->subWeek()->format('Y-m-d'),
            'month' => now()->subMonth()->format('Y-m-d'),
            'year' => now()->subYear()->format('Y-m-d'),
            default => null,
        };
    }

    private function nonEmpty(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : null;

        return ($value === null || $value === '') ? null : $value;
    }

    /**
     * Grounding chunks carry only {uri, title}; the human-readable snippet lives
     * in groundingSupports[].segment.text, linked back by groundingChunkIndices.
     * Collapse those into one snippet per chunk index.
     *
     * @param  array<mixed>  $supports
     * @return array<int, string>
     */
    private function snippetsByChunk(array $supports): array
    {
        $byChunk = [];
        foreach ($supports as $support) {
            if (! is_array($support)) {
                continue;
            }
            $text = trim((string) ($support['segment']['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            foreach ((array) ($support['groundingChunkIndices'] ?? []) as $chunkIndex) {
                if (! is_int($chunkIndex)) {
                    continue;
                }
                $byChunk[$chunkIndex] = isset($byChunk[$chunkIndex])
                    ? $byChunk[$chunkIndex].' '.$text
                    : $text;
            }
        }

        return $byChunk;
    }

    private function endpoint(): string
    {
        $base = rtrim((string) config('agents.web.gemini.endpoint'), '/');
        $model = (string) config('agents.web.gemini.model');

        return "{$base}/models/{$model}:generateContent";
    }
}
