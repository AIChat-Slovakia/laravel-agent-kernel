<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * The tool-result presentation contract (ADR-0024 §43): the slim projection
 * that rides the `tool_end` event as `entities` and renders in the chat
 * timeline. The gateway patch used to do this slimming; in-process it's a
 * per-tool projection with central caps (≤20 entities, ≤2KB each) — the full
 * raw result goes to the tool-run detail log, never into blocks.
 */
interface PresentsEntities
{
    /**
     * Entity shape: {label: string, url?: string, thumbnail?: string} —
     * exactly what AssistantBlocks.vue renders.
     *
     * @param  array<string, mixed>  $result  the tool's full result
     * @return list<array<string, mixed>>
     */
    public function toEntities(array $result): array;
}
