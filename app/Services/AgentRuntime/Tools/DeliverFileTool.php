<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\DeliversFile;
use App\Models\AiEmployee;
use App\Services\Agent\AgentFileStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * deliver_file (ADR-0024 §40): hand a generated file to the user — the
 * in-process successor of the VM `message` built-in's upload-file action, the
 * only path a roadmap/socials CSV ever reached the chat. Stores the bytes on
 * the object-storage disk under the employee's outbound prefix and records the
 * delivery; AgentTurnRunner turns that into a durable `file` block. A user-
 * facing write, so a failed turn that delivered never silently auto-retries.
 */
final class DeliverFileTool implements DeclaresSideEffects, DeliversFile, Tool
{
    /** @var array{path: string, name: string, size: int}|null */
    private ?array $delivered = null;

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'deliver_file';
    }

    public function description(): string
    {
        return 'deliver_file: hand a file to the user in the chat. Pass the file name and either '
            .'content (the text/CSV/markdown to save) or reference (an existing storage key). '
            .'The user gets a downloadable card.';
    }

    public function hasSideEffects(): bool
    {
        return true;
    }

    public function deliveredFile(): ?array
    {
        return $this->delivered;
    }

    public function handle(ToolRequest $request): string
    {
        $this->delivered = null;

        $name = trim((string) ($request['name'] ?? ''));
        if ($name === '') {
            return 'Refused: a file name is required.';
        }

        $store = app(AgentFileStore::class);

        // Either deliver an existing stored file by reference, or store inline
        // content the agent just produced.
        $reference = isset($request['reference']) ? trim((string) $request['reference']) : '';
        if ($reference !== '') {
            if (! $store->exists($this->employee, $reference)) {
                return 'Refused: no stored file matches that reference.';
            }
            $path = $reference;
        } else {
            if (! isset($request['content'])) {
                return 'Refused: provide content or a reference to deliver.';
            }
            $path = $store->storeOutbound($this->employee, $name, (string) $request['content']);
        }

        $this->delivered = [
            'path' => $path,
            'name' => $name,
            'size' => $store->size($this->employee, $path),
        ];

        return (string) json_encode(['status' => 'delivered', 'name' => $name, 'size' => $this->delivered['size']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('The file name shown to the user, e.g. "content-roadmap.csv".')
                ->required(),
            'content' => $schema->string()
                ->description('The file contents to save and deliver. Use this OR reference.'),
            'reference' => $schema->string()
                ->description('An existing storage key to deliver instead of new content.'),
        ];
    }
}
