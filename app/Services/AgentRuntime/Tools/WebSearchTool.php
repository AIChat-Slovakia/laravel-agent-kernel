<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\PresentsEntities;
use App\Services\AgentRuntime\Contracts\WebSearchProvider;
use App\Services\AgentRuntime\WebSearchBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * web_search (ADR-0024 §39): search the open web and get back {title, url,
 * snippet} triples that feed web_fetch — the in-process successor of the VM
 * web_search built-in (~20 skill refs). Gemini-grounding-backed by default
 * (ENG-578 option B) behind a swappable provider. A 5/turn budget (PRD Pinned
 * defaults). Read only — no side effects.
 */
final class WebSearchTool implements DeclaresSideEffects, PresentsEntities, Tool
{
    /** @var list<array{title: string, url: string, snippet: string}> */
    private array $lastResults = [];

    public function name(): string
    {
        return 'web_search';
    }

    public function description(): string
    {
        return 'web_search: search the open web for a query and get back titles, URLs, and snippets. '
            .'Prefer this over web_fetch for "find / look up" tasks, then web_fetch a specific result URL. '
            .'Up to 5 searches per turn.';
    }

    public function handle(ToolRequest $request): string
    {
        $query = trim((string) ($request['query'] ?? ''));
        if ($query === '') {
            return 'Refused: query is required.';
        }

        $provider = app(WebSearchProvider::class);
        if (! $provider->isConfigured()) {
            // A config failure, not a retryable web error — say so plainly and
            // don't spend the turn's search budget on it.
            return 'Web search is not configured (no search API key).';
        }

        $budget = app(WebSearchBudget::class);
        if ($budget->exhausted()) {
            return 'Web search budget reached ('.(int) config('agents.web.search_budget')
                .'/turn). Work with the results you already have.';
        }
        $budget->consume();

        $count = max(1, min(10, (int) ($request['count'] ?? 5)));

        try {
            $this->lastResults = $provider->search($query, $count, [
                'freshness' => isset($request['freshness']) ? (string) $request['freshness'] : null,
                'date_after' => isset($request['date_after']) ? (string) $request['date_after'] : null,
                'date_before' => isset($request['date_before']) ? (string) $request['date_before'] : null,
            ]);
        } catch (\Throwable $e) {
            return 'Web search failed: '.$e->getMessage();
        }

        return (string) json_encode([
            'query' => $query,
            'count' => count($this->lastResults),
            'results' => $this->lastResults,
        ], JSON_UNESCAPED_SLASHES);
    }

    public function hasSideEffects(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url: string}>
     */
    public function toEntities(array $result): array
    {
        $entities = [];
        foreach ($this->lastResults as $hit) {
            $entities[] = ['label' => mb_substr($hit['title'] !== '' ? $hit['title'] : $hit['url'], 0, 200), 'url' => $hit['url']];
        }

        return $entities;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('What to search the web for.')
                ->required(),
            'count' => $schema->integer()
                ->description('How many results (1-10, default 5).'),
            'freshness' => $schema->string()
                ->description('Time filter: day | week | month | year.'),
            'date_after' => $schema->string()
                ->description('Only results after this date (YYYY-MM-DD).'),
            'date_before' => $schema->string()
                ->description('Only results before this date (YYYY-MM-DD).'),
        ];
    }
}
