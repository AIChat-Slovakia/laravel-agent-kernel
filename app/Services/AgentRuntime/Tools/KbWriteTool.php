<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\AgentKb\KbStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * kb_write (ADR-0024 §19): replace a knowledge-base document's body wholesale,
 * creating it if absent.
 *
 * The destructive counterpart to kb_append, and the description below says so in
 * the words a model needs to hear — "replaces the entire body" — because a model
 * reaching for "save this" will pick whichever tool sounds more like saving. Given
 * an ambiguous choice it will overwrite a document it meant to add to, and the lost
 * content is not recoverable.
 */
final class KbWriteTool implements DeclaresSideEffects, PresentsEntities, Tool
{
    private ?string $lastTitle = null;

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'kb_write';
    }

    public function description(): string
    {
        return 'kb_write: REPLACE the entire body of a knowledge-base document, creating it if it '
            .'does not exist. Everything currently in the document is discarded and cannot be '
            .'recovered. Prefer kb_append when you are adding to a document; use kb_write only '
            .'when you intend to rewrite it from scratch.';
    }

    public function hasSideEffects(): bool
    {
        return true;
    }

    public function handle(ToolRequest $request): string
    {
        $slug = trim((string) ($request['slug'] ?? ''));
        if ($slug === '') {
            return 'Refused: slug is required.';
        }

        // `body` may legitimately be empty — emptying a document is a real intent —
        // but it must be PRESENT. Treating a missing key as "" would let a
        // malformed call silently wipe a document.
        if (! isset($request['body'])) {
            return 'Refused: body is required. To empty a document, pass an empty string explicitly.';
        }

        try {
            $result = app(KbStore::class)->writeDocument(
                $this->employee,
                $slug,
                (string) $request['body'],
                is_string($request['title'] ?? null) ? $request['title'] : null,
            );
        } catch (\InvalidArgumentException $e) {
            return 'Refused: '.$e->getMessage();
        }

        $this->lastTitle = $result['title'];

        return (string) json_encode($result);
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
                ->description('The document slug — lower-case letters, digits, dashes, dots or underscores.')
                ->required(),
            'body' => $schema->string()
                ->description('The complete new markdown body. This REPLACES the existing content entirely.')
                ->required(),
            'title' => $schema->string()
                ->description('Human-readable title. Set on create; on an existing document, only changed if given.'),
        ];
    }
}
