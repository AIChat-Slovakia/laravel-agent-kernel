<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\AgentKb\KbStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * kb_list (ADR-0024 §19): every knowledge-base document this agent has, slug and
 * title only. A read: no side effects.
 *
 * Bodies are never included. The same index is already in the system prompt tail, so
 * this tool matters mainly after the agent has WRITTEN something this turn — the
 * prompt was built before that write and cannot show it.
 */
final class KbListTool implements PresentsEntities, Tool
{
    /** @var list<array{slug: string, title: string}> */
    private array $lastDocuments = [];

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'kb_list';
    }

    public function description(): string
    {
        return 'kb_list: list the slugs and titles of every document in your knowledge base. '
            .'Returns no document bodies — use kb_read for those, or kb_search to find a slug '
            .'by content.';
    }

    public function handle(ToolRequest $request): string
    {
        $this->lastDocuments = app(KbStore::class)->listDocuments($this->employee);

        return (string) json_encode([
            'returned' => count($this->lastDocuments),
            'items' => $this->lastDocuments,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string}>
     */
    public function toEntities(array $result): array
    {
        return array_map(
            static fn (array $doc): array => ['label' => $doc['title']],
            $this->lastDocuments,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
