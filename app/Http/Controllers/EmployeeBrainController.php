<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AiEmployee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class EmployeeBrainController extends Controller
{
    private const ALLOWED_FILES = [
        'SOUL.md',
        'TOOLS.md',
        'HEARTBEAT.md',
        'MEMORY.md',
        'AGENTS.md',
        'IDENTITY.md',
    ];

    private const FILE_DESCRIPTIONS = [
        'SOUL.md' => 'Personality and behavior',
        'TOOLS.md' => 'Tools and integrations',
        'HEARTBEAT.md' => 'Periodic tasks',
        'MEMORY.md' => 'Long-term memory',
        'AGENTS.md' => 'Session instructions',
        'IDENTITY.md' => 'Name, role, persona',
    ];

    /**
     * Laravel-cohort mapping from a brain file to its `employee_workspace_files`
     * row (ENG-618). For that cohort the agent's memory IS the DB, so these files
     * read/write the table directly — no VM gateway. Files without a mapping
     * (TOOLS/HEARTBEAT/AGENTS are VM-only concepts) fall back to the DB template.
     */
    private const WORKSPACE_FILE_MAP = [
        'SOUL.md' => 'soul',
        'IDENTITY.md' => 'identity',
        'MEMORY.md' => 'memory',
    ];

    /** GET /employees/{employee}/brain */
    public function show(Request $request, AiEmployee $employee): Response
    {
        $this->authorize('brain', $employee);

        $employee->load('blueprint');

        return Inertia::render('Employees/Brain', [
            'employee' => $employee,
            'files' => $this->buildFileList(),
            'descriptions' => self::FILE_DESCRIPTIONS,
        ]);
    }

    /** GET /employees/{employee}/brain/{file} */
    public function getFile(Request $request, AiEmployee $employee, string $file): JsonResponse
    {
        $this->authorize('brain', $employee);
        $this->validateFilename($file);

        $employee->load('blueprint');

        $content = $this->resolveContent($employee, $file);

        return response()->json([
            'filename' => $file,
            'content' => $content,
            'source' => 'db',
        ]);
    }

    /** PUT /employees/{employee}/brain/{file} */
    public function updateFile(Request $request, AiEmployee $employee, string $file): JsonResponse
    {
        $this->authorize('brain', $employee);
        $this->validateFilename($file);

        $request->validate(['content' => 'required|string']);

        $content = $request->input('content');

        // The workspace-files table is the source of truth the runtime actually
        // reads. Write it and stop — no legacy JSON.
        if (($name = $this->workspaceFileName($file)) !== null) {
            $employee->workspaceFiles()->updateOrCreate(
                ['name' => $name],
                ['body' => $content, 'updated_by' => 'user'],
            );

            return response()->json(['saved' => true, 'source' => 'db']);
        }

        // Files without a workspace-files mapping persist to the JSON column.
        $employee->workspace_files = array_merge(
            $employee->workspace_files ?? [],
            [$file => $content]
        );
        $employee->save();

        return response()->json(['saved' => true, 'source' => 'db']);
    }

    // -------------------------------------------------------------------------

    /** @return array<int, array{name: string, description: string}> */
    private function buildFileList(): array
    {
        return collect(self::ALLOWED_FILES)->map(fn (string $f) => [
            'name' => $f,
            'description' => self::FILE_DESCRIPTIONS[$f],
        ])->all();
    }

    private function validateFilename(string $filename): void
    {
        // Path traversal guard
        if (
            str_contains($filename, '/') ||
            str_contains($filename, '\\') ||
            str_contains($filename, '..')
        ) {
            abort(403, 'Invalid filename.');
        }

        if (! in_array($filename, self::ALLOWED_FILES, true)) {
            abort(403, 'File not allowed.');
        }
    }

    private function resolveContent(AiEmployee $employee, string $file): string
    {
        // Read the workspace-files row directly (falling back to the DB template
        // when the agent hasn't written it yet).
        if (($name = $this->workspaceFileName($file)) !== null) {
            $body = $employee->workspaceFiles()->where('name', $name)->value('body');
            if (is_string($body) && $body !== '') {
                return $body;
            }
        }

        return $this->contentFromDb($employee, $file);
    }

    private function contentFromDb(AiEmployee $employee, string $file): string
    {
        // Check workspace_files JSON column first
        $stored = $employee->workspace_files[$file] ?? null;
        if ($stored !== null) {
            return $stored;
        }

        // Fall back to blueprint templates
        $blueprint = $employee->blueprint;

        return match ($file) {
            'SOUL.md' => $blueprint->soul_template ?? "# Soul\n\nThis employee has not been configured yet.",
            'HEARTBEAT.md' => $blueprint->heartbeat_template ?? "# Heartbeat\n\nNo heartbeat configuration yet.",
            'TOOLS.md' => $blueprint->tools_template ?? "# Tools\n\nNo tools configuration yet.",
            'MEMORY.md' => "# Long-term Memory\n\nNo memory data available yet.",
            'AGENTS.md' => "# Agents\n\nNo session instructions yet.",
            'IDENTITY.md' => "# Identity\n\nNo identity configuration yet.",
            default => '',
        };
    }

    /**
     * The `employee_workspace_files` row name a brain file maps to, or null when
     * the file has no table-backed equivalent (ENG-618).
     */
    private function workspaceFileName(string $file): ?string
    {
        return self::WORKSPACE_FILE_MAP[$file] ?? null;
    }
}
