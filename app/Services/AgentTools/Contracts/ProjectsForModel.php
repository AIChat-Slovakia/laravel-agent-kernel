<?php

declare(strict_types=1);

namespace App\Services\AgentTools\Contracts;

/**
 * The leanness contract (ENG-691) projection seam: a tool declares HOW its full
 * execute() result is trimmed down to the model-facing view, keeping only the
 * decision-relevant fields. Heavy / render-only data (signed media URLs,
 * thumbnails, raw upstream payloads) stays in the FULL result — consumed by the
 * card/entity channel and the server-side stash — and never reaches the model.
 *
 * This is the PRIMARY mechanism for keeping a tool result inside the turn's
 * context budget; the AgentToolAdapter byte-cap (capResult) is only the
 * last-resort net that shouldn't fire once a heavy tool projects properly.
 *
 * Optional capability, mirroring DeclaresSideEffects / PresentsEntities: a tool
 * that doesn't implement it is the identity projection (the full result is what
 * the model sees). AgentToolAdapter::handle() applies it after execute().
 */
interface ProjectsForModel
{
    /**
     * The model-facing projection of a full execute() result. Return the same
     * shape with heavy/render-only fields dropped; the full $result is retained
     * by the caller for the card and stash, so nothing here is destructive.
     *
     * Keyed by $action because one tool's actions differ in what they return —
     * an action with nothing to trim returns $result unchanged (identity).
     *
     * @param  array<string, mixed>  $result  the tool's full execute() result
     * @return array<string, mixed>
     */
    public function projectForModel(array $result, string $action): array;
}
