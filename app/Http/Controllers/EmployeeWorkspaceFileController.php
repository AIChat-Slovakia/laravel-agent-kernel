<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AiEmployee;
use App\Models\EmployeeWorkspaceFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dashboard editor for the per-agent workspace files (ENG-625, ADR-0024 §16):
 * the four editable DB files soul/identity/user/memory (ENG-590). Reads and
 * writes {@see EmployeeWorkspaceFile} directly — the same rows the runtime
 * reads each turn — with the 64KB cap and `updated_by='user'`. Concurrency is
 * last-write-wins with an optional `expected_updated_at` conflict warning (the
 * agent may edit the same file via its tools).
 */
final class EmployeeWorkspaceFileController extends Controller
{
    /** GET /employees/{employee}/workspace-files */
    public function index(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('viewFiles', $employee);

        $rows = $employee->workspaceFiles()->get()->keyBy('name');

        $files = collect(EmployeeWorkspaceFile::NAMES)->map(function (string $name) use ($rows): array {
            $row = $rows->get($name);

            return [
                'name' => $name,
                'body' => (string) ($row->body ?? ''),
                'updated_by' => $row->updated_by ?? null,
                'updated_at' => $row?->updated_at?->toISOString(),
            ];
        })->all();

        return response()->json(['files' => $files]);
    }

    /** PUT /employees/{employee}/workspace-files/{name} */
    public function update(Request $request, AiEmployee $employee, string $name): JsonResponse
    {
        $this->authorize('updateFiles', $employee);

        abort_unless(in_array($name, EmployeeWorkspaceFile::NAMES, true), 404, 'Unknown workspace file.');

        $validated = $request->validate([
            'body' => ['present', 'string', 'max:'.EmployeeWorkspaceFile::MAX_BYTES],
            'expected_updated_at' => ['sometimes', 'nullable', 'string'],
        ]);

        $existing = $employee->workspaceFiles()->where('name', $name)->first();

        // Last-write-wins with a conflict warning: if the caller sent the
        // timestamp it read and the row moved since (e.g. the agent wrote it),
        // refuse so the editor can surface a reload prompt.
        $expected = $validated['expected_updated_at'] ?? null;
        if ($expected !== null && $existing !== null
            && $existing->updated_at?->toISOString() !== $expected) {
            return response()->json([
                'conflict' => true,
                'message' => 'This file changed since you opened it. Reload to see the latest.',
                'current_updated_at' => $existing->updated_at?->toISOString(),
            ], 409);
        }

        $file = $employee->workspaceFiles()->updateOrCreate(
            ['name' => $name],
            ['body' => $validated['body'], 'updated_by' => 'user'],
        );

        return response()->json([
            'saved' => true,
            'name' => $name,
            'updated_at' => $file->updated_at?->toISOString(),
        ]);
    }
}
