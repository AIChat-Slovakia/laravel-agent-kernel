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
 * kb_append (ADR-0024 §19): add a block to the end of a knowledge-base document,
 * creating the document if it does not exist yet. The agent's "remember this".
 *
 * Declaring side effects is load-bearing rather than decorative: a turn that
 * appended and then failed must NOT be auto-retried, or the same note lands twice.
 * AgentTurnJob reads {@see hasSideEffects()} to make exactly that call.
 */
final class KbAppendTool implements DeclaresSideEffects, PresentsEntities, Tool
{
    private ?string $lastTitle = null;

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'kb_append';
    }

    public function description(): string
    {
        return 'kb_append: add a block of markdown to the end of a knowledge-base document, '
            .'creating it if it does not exist. Use this to record something you learned or '
            .'produced so it survives past this conversation. To replace a document wholesale, '
            .'use kb_write instead.';
    }

    public function hasSideEffects(): bool
    {
        return true;
    }

    public function handle(ToolRequest $request): string
    {
        $slug = trim((string) ($request['slug'] ?? ''));
        $body = rtrim((string) ($request['body'] ?? ''));

        if ($slug === '') {
            return 'Refused: slug is required.';
        }
        if ($body === '') {
            return 'Refused: body is required — an empty append would do nothing.';
        }

        try {
            $result = app(KbStore::class)->appendToDocument(
                $this->employee,
                $slug,
                $body,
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
                ->description('The document slug — lower-case letters, digits, dashes, dots or underscores (e.g. "meeting-notes").')
                ->required(),
            'body' => $schema->string()
                ->description('The markdown block to append. It is separated from existing content by a blank line.')
                ->required(),
            'title' => $schema->string()
                ->description('Human-readable title, used only when the document is being created. Defaults to a title derived from the slug.'),
        ];
    }
}
