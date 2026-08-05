<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\AgentKb\KbKeywordSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * kb_search (ADR-0027): keyword search across this agent's knowledge-base
 * documents, returning slug, title and a matching excerpt. A read: no side effects.
 *
 * The excerpt exists so the agent can judge relevance without a `kb_read` per hit —
 * without it, a five-result search costs five more tool calls to act on.
 *
 * ⚠️ Keyword, not semantic. Searching for a concept in words the document does not
 * use returns nothing, and "nothing" here means "no lexical match", not "you have no
 * notes on this". The description below tells the model that, because a model
 * treating an empty result as an absence of knowledge will confidently start from
 * scratch over the top of what it already wrote.
 */
final class KbSearchTool implements PresentsEntities, Tool
{
    /** @var list<array{slug: string, title: string, excerpt: string}> */
    private array $lastItems = [];

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'kb_search';
    }

    public function description(): string
    {
        return 'kb_search: find knowledge-base documents by KEYWORD, returning each match\'s slug, '
            .'title and a snippet. Matching is lexical, not semantic — no results means no document '
            .'contained your words, not that nothing relevant exists, so retry with the words the '
            .'document itself would use, or check kb_list.';
    }

    public function handle(ToolRequest $request): string
    {
        $query = trim((string) ($request['query'] ?? ''));
        if ($query === '') {
            return 'Refused: query is required.';
        }

        $k = (int) ($request['k'] ?? 10);
        $k = max(1, min(25, $k));

        $result = app(KbKeywordSearch::class)->searchDocuments($this->employee, $query, $k);
        $this->lastItems = $result['items'];

        return (string) json_encode($result);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string}>
     */
    public function toEntities(array $result): array
    {
        return array_map(
            static fn (array $item): array => ['label' => $item['title']],
            $this->lastItems,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('Keywords to search for. Punctuation is ignored; terms are matched with prefix recall.')
                ->required(),
            'k' => $schema->integer()
                ->description('Maximum matches to return (1–25, default 10).'),
        ];
    }
}
