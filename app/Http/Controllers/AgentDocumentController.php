<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AgentDocument;
use App\Models\AiEmployee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard editor for the markdown knowledge base (ENG-625, ADR-0024 §19):
 * the per-agent `agent_documents` rows (ENG-584). Full CRUD; kb_read + keyword
 * search (MySQL FULLTEXT, ADR-0027) reflect the edit immediately. Owner/admin
 * only; last-write-wins with an optional conflict warning.
 */
final class AgentDocumentController extends Controller
{
    /** GET /employees/{employee}/kb-documents */
    public function index(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('viewFiles', $employee);

        $documents = $employee->agentDocuments()
            ->orderBy('slug')
            ->get(['id', 'slug', 'title', 'updated_at'])
            ->map(fn (AgentDocument $doc): array => [
                'id' => $doc->id,
                'slug' => $doc->slug,
                'title' => $doc->title,
                'updated_at' => $doc->updated_at?->toISOString(),
            ])->all();

        return response()->json(['documents' => $documents]);
    }

    /** GET /employees/{employee}/kb-documents/{document} */
    public function show(Request $request, AiEmployee $employee, int $document): JsonResponse
    {
        $this->authorize('viewFiles', $employee);

        $doc = $this->ownedDocument($employee, $document);

        return response()->json([
            'id' => $doc->id,
            'slug' => $doc->slug,
            'title' => $doc->title,
            'body' => $doc->body,
            'updated_at' => $doc->updated_at?->toISOString(),
        ]);
    }

    /** POST /employees/{employee}/kb-documents */
    public function store(Request $request, AiEmployee $employee): JsonResponse
    {
        $this->authorize('updateFiles', $employee);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['present', 'string'],
        ]);

        // Uniqueness is per-employee and must run on the agent_documents
        // connection (not the app default), so check it through the relation.
        if ($employee->agentDocuments()->where('slug', $validated['slug'])->exists()) {
            throw ValidationException::withMessages(['slug' => 'A document with this slug already exists.']);
        }

        $doc = $employee->agentDocuments()->create($validated);

        return response()->json([
            'id' => $doc->id,
            'slug' => $doc->slug,
            'updated_at' => $doc->updated_at?->toISOString(),
        ], 201);
    }

    /** PUT /employees/{employee}/kb-documents/{document} */
    public function update(Request $request, AiEmployee $employee, int $document): JsonResponse
    {
        $this->authorize('updateFiles', $employee);

        $doc = $this->ownedDocument($employee, $document);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'body' => ['sometimes', 'string'],
            'expected_updated_at' => ['sometimes', 'nullable', 'string'],
        ]);

        $expected = $validated['expected_updated_at'] ?? null;
        if ($expected !== null && $doc->updated_at?->toISOString() !== $expected) {
            return response()->json([
                'conflict' => true,
                'message' => 'This document changed since you opened it. Reload to see the latest.',
                'current_updated_at' => $doc->updated_at?->toISOString(),
            ], 409);
        }

        $doc->update(array_intersect_key($validated, array_flip(['title', 'body'])));

        return response()->json([
            'saved' => true,
            'id' => $doc->id,
            'updated_at' => $doc->fresh()?->updated_at?->toISOString(),
        ]);
    }

    /** DELETE /employees/{employee}/kb-documents/{document} */
    public function destroy(Request $request, AiEmployee $employee, int $document): JsonResponse
    {
        $this->authorize('updateFiles', $employee);

        $this->ownedDocument($employee, $document)->delete();

        return response()->json(['deleted' => true]);
    }

    private function ownedDocument(AiEmployee $employee, int $documentId): AgentDocument
    {
        $doc = $employee->agentDocuments()->find($documentId);
        abort_if($doc === null, 404, 'Document not found.');

        return $doc;
    }
}
