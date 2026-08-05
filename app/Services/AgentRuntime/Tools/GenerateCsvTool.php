<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\DeliversFile;
use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\Agent\AgentFileStore;
use App\Services\AgentRuntime\CsvEmitter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * generate_csv (ADR-0024 §23, §40): the in-process port of emit-csv.py, wired
 * straight to the deliver_file path — one tool call takes the agent from rows
 * to a downloadable file block. CSV bytes are byte-identical to the Python
 * original (CsvEmitter). A user-facing write: side-effecting.
 */
final class GenerateCsvTool implements DeclaresSideEffects, DeliversFile, PresentsEntities, Tool
{
    /** @var array{path: string, name: string, size: int}|null */
    private ?array $delivered = null;

    private int $lastRowCount = 0;

    public function __construct(private readonly AiEmployee $employee) {}

    public function name(): string
    {
        return 'generate_csv';
    }

    public function description(): string
    {
        return 'generate_csv: when the user asks for a CSV or export, build one and deliver it as a '
            .'downloadable file. Do NOT call this unless a file was requested — a reply plus saved '
            .'records is the normal deliverable. type "roadmap" (Creative Testing Roadmap) or '
            .'"socials" (social content plan); rows is the array of records (required, non-empty).';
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

        $type = (string) ($request['type'] ?? '');
        if (! in_array($type, ['roadmap', 'socials'], true)) {
            return 'Refused: type must be "roadmap" or "socials".';
        }

        $rows = array_values(array_map(
            fn ($r): array => (array) $r,
            is_array($request['rows'] ?? null) ? $request['rows'] : [],
        ));
        $this->lastRowCount = count($rows);

        // Never deliver a header-only ("empty") CSV. A stray call with no rows —
        // e.g. the agent reaching for a CSV nobody asked for — would otherwise
        // hand the user a useless empty file (the original ENG report). Refuse
        // instead so the deliver path can only ever produce a populated file.
        if ($rows === []) {
            return 'Refused: no rows to write — pass the run\'s rows, or skip the CSV when there\'s nothing to export.';
        }

        $emitter = app(CsvEmitter::class);
        $csv = $type === 'roadmap'
            ? $emitter->roadmap($rows, (string) ($request['budget'] ?? ''))
            : $emitter->socials($rows);

        $name = $this->fileName($request['name'] ?? null, $type);
        $store = app(AgentFileStore::class);
        $path = $store->storeOutbound($this->employee, $name, $csv);
        $this->delivered = ['path' => $path, 'name' => $name, 'size' => $store->size($this->employee, $path)];

        return (string) json_encode(['status' => 'delivered', 'name' => $name, 'rows' => $this->lastRowCount, 'size' => $this->delivered['size']]);
    }

    private function fileName(mixed $requested, string $type): string
    {
        $name = is_string($requested) && trim($requested) !== '' ? trim($requested) : ($type === 'roadmap' ? 'creative-roadmap.csv' : 'social-plan.csv');

        return str_ends_with(strtolower($name), '.csv') ? $name : $name.'.csv';
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string}>
     */
    public function toEntities(array $result): array
    {
        $name = $this->delivered['name'] ?? 'file.csv';

        return [['label' => sprintf('%s — %d rows', $name, $this->lastRowCount)]];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()
                ->description('"roadmap" (Creative Testing Roadmap) or "socials" (social content plan).')
                ->required(),
            'rows' => $schema->array()
                ->description('The array of record objects to write as CSV rows.')
                ->required(),
            'budget' => $schema->string()
                ->description('roadmap only: the run-level per-cell budget string applied to every row.'),
            'name' => $schema->string()
                ->description('Optional output filename (a .csv suffix is added if missing).'),
        ];
    }
}
