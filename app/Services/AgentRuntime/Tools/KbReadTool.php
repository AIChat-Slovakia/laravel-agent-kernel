<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\AgentKb\KbStore;
use App\Services\AgentTools\Support\LargeTextProjection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * kb_read (ADR-0024 §19): read a whole-file KB document by slug — the
 * server-side successor of catting a workspace/knowledge-base/** markdown
 * file. A read: no side effects.
 */
final class KbReadTool implements PresentsEntities, Tool
{
    private ?string $lastTitle = null;

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'kb_read';
    }

    public function description(): string
    {
        return 'kb_read: fetch the full markdown of a knowledge-base document by its slug '
            .'(e.g. brand voice, guidelines). Use kb_search to find the slug first.';
    }

    public function handle(ToolRequest $request): string
    {
        $slug = trim((string) ($request['slug'] ?? ''));
        if ($slug === '') {
            return 'Refused: slug is required.';
        }

        $document = app(KbStore::class)->readDocument($this->employee, $slug);
        if ($document === null) {
            return "Not found: no knowledge-base document with slug \"{$slug}\".";
        }
        $this->lastTitle = $document['title'];

        // Large-text tier (ENG-700/ENG-695): a long KB doc is previewed as a
        // markdown outline, not inlined whole. The native id is the slug, so the
        // model drills the full body by re-calling kb_read with a pre-filled
        // `_full_offset` breadcrumb, paged under the 32 KB backstop.
        $body = (string) $document['body'];
        $head = ['slug' => $document['slug'], 'title' => $document['title']];
        $fullVia = fn (int $offset): array => ['slug' => $slug, '_full_offset' => $offset];

        if (($offset = $request['_full_offset'] ?? null) !== null) {
            return (string) json_encode($head + LargeTextProjection::page($body, (int) $offset, $fullVia));
        }

        $projection = LargeTextProjection::project($body, $fullVia, null, LargeTextProjection::FORMAT_MARKDOWN);

        return (string) json_encode($projection === null ? $head + ['body' => $body] : $head + $projection);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string}>
     */
    public function toEntities(array $result): array
    {
        $title = $this->lastTitle ?? (is_string($result['title'] ?? null) ? $result['title'] : null);

        return $title === null ? [] : [['label' => $title]];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()
                ->description('The document slug (its filename-ish identity).')
                ->required(),
            '_full_offset' => $schema->integer()
                ->description('Internal paging cursor — do not set by hand. When a long document is previewed, copy the `full_via` breadcrumb the tool returns to read the next window in full.'),
        ];
    }
}
