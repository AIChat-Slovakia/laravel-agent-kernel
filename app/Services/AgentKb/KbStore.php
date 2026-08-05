<?php

declare(strict_types=1);

namespace App\Services\AgentKb;

use App\Models\AgentDocument;
use App\Models\AiEmployee;
use Illuminate\Support\Str;

/**
 * The agent's long-term memory: whole markdown documents, one row per document,
 * scoped to a single agent (ADR-0024 §19, ADR-0027).
 *
 * This is deliberately a DOCUMENT store and nothing more. Read, write, append,
 * list, search. The `kb_*` tools are thin wrappers over these methods.
 *
 * ## Why documents and not records
 *
 * Upstream this class was two stores sharing a name: these document methods, plus a
 * structured-record half (append/upsert/list over a typed taxonomy of domain
 * objects, with dedup keys, parent-link validation and per-kind write rules). That
 * half was ~670 of the original 823 lines and was inseparable from one product's
 * content model, so it does not ship.
 *
 * If you need structured records, build them as their own models with their own
 * tools. Do not widen this class to carry both again — free text a model wrote and
 * typed rows a schema governs have genuinely different concerns, and merging them is
 * what made the original impossible to lift out.
 *
 * ## Tenancy
 *
 * Every method reaches rows through `$employee->agentDocuments()`, never
 * `AgentDocument::query()`. That relation IS the tenant boundary; going around it is
 * how one agent ends up reading another's memory.
 */
final class KbStore
{
    /**
     * Slug rules: lower-case, digits, dash, underscore, dot. Slugs arrive straight
     * from tool arguments — i.e. from model output — so rejecting anything else
     * keeps an invented slug from turning into a path traversal or a wildcard.
     */
    private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,127}$/';

    /**
     * Read one document by slug. Null when this agent has no such document.
     *
     * @return array{slug: string, title: string, body: string}|null
     */
    public function readDocument(AiEmployee $employee, string $slug): ?array
    {
        $document = $employee->agentDocuments()->where('slug', $this->normalizeSlug($slug))->first();
        if ($document === null) {
            return null;
        }

        return ['slug' => $document->slug, 'title' => $document->title, 'body' => $document->body];
    }

    /**
     * Create or overwrite a document's body wholesale.
     *
     * This UPSERTS, where the original returned false for an unknown slug. An agent
     * told to remember something should not have to discover that the document must
     * already exist — that asymmetry produced turns where the agent reported saving
     * something it had not saved, and nothing in the transcript showed the miss.
     *
     * @param  string|null  $title  derived from the slug on create when omitted; on update, only applied if given
     * @return array{slug: string, title: string, created: bool}
     */
    public function writeDocument(AiEmployee $employee, string $slug, string $body, ?string $title = null): array
    {
        $slug = $this->normalizeSlug($slug);

        $document = $employee->agentDocuments()->where('slug', $slug)->first();

        if ($document === null) {
            $document = $employee->agentDocuments()->create([
                'slug' => $slug,
                'title' => $this->resolveTitle($title, $slug),
                'body' => $body,
            ]);

            return ['slug' => $document->slug, 'title' => $document->title, 'created' => true];
        }

        $attributes = ['body' => $body];
        if ($title !== null && trim($title) !== '') {
            $attributes['title'] = trim($title);
        }
        $document->update($attributes);

        return ['slug' => $document->slug, 'title' => $document->title, 'created' => false];
    }

    /**
     * Append a block to the end of a document, creating it if absent.
     *
     * A blank line separates the existing body from the new block, so successive
     * appends stay valid markdown rather than welding a heading onto the line above
     * it.
     *
     * @return array{slug: string, title: string, created: bool, appended_chars: int}
     */
    public function appendToDocument(AiEmployee $employee, string $slug, string $block, ?string $title = null): array
    {
        $slug = $this->normalizeSlug($slug);
        $block = rtrim($block);

        $document = $employee->agentDocuments()->where('slug', $slug)->first();

        if ($document === null) {
            $created = $this->writeDocument($employee, $slug, $block, $title);

            return [...$created, 'appended_chars' => strlen($block)];
        }

        $existing = rtrim((string) $document->body);
        $document->update([
            'body' => $existing === '' ? $block : $existing."\n\n".$block,
        ]);

        return [
            'slug' => $document->slug,
            'title' => $document->title,
            'created' => false,
            'appended_chars' => strlen($block),
        ];
    }

    /**
     * Every document this agent has, slug + title only.
     *
     * Bodies are deliberately excluded: this feeds the KNOWLEDGE BASE INDEX in the
     * system prompt, and inlining bodies there is exactly what `kb_read` exists to
     * avoid. A hundred documents should cost a hundred lines of prompt, not a
     * hundred documents' worth of tokens.
     *
     * @return list<array{slug: string, title: string}>
     */
    public function listDocuments(AiEmployee $employee): array
    {
        return $employee->agentDocuments()
            ->orderBy('slug')
            ->get(['slug', 'title'])
            ->map(fn (AgentDocument $d): array => ['slug' => $d->slug, 'title' => $d->title])
            ->values()
            ->all();
    }

    /** Whether this agent has a document under the given slug. */
    public function hasDocument(AiEmployee $employee, string $slug): bool
    {
        return $employee->agentDocuments()->where('slug', $this->normalizeSlug($slug))->exists();
    }

    /**
     * Coerce a caller-supplied slug into the accepted shape, or reject it.
     *
     * Normalizes the harmless variation a model introduces (case, spaces, a `.md`
     * suffix it added because the prompt calls these documents) and refuses the
     * dangerous kind outright rather than sanitizing it into something that
     * silently addresses the wrong row.
     *
     * @throws \InvalidArgumentException on a slug that cannot be made safe
     */
    private function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/\.md$/', '', $slug) ?? $slug;
        $slug = str_replace(' ', '-', $slug);

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new \InvalidArgumentException(
                "Unsafe knowledge-base slug [{$slug}] — use lower-case letters, digits, dashes, dots or underscores.",
            );
        }

        return $slug;
    }

    private function resolveTitle(?string $title, string $slug): string
    {
        $title = trim((string) $title);

        return $title !== '' ? $title : Str::headline(str_replace(['-', '_', '.'], ' ', $slug));
    }
}
