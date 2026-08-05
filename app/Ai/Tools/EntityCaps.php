<?php

declare(strict_types=1);

namespace App\Ai\Tools;

/**
 * Central caps for tool-result entities (ADR-0024 §43, PRD Pinned defaults):
 * ≤20 entities per tool_end, ≤2KB each. Enforced HERE, not per presenter —
 * a forgotten cap in one tool must never bloat chat_messages.blocks.
 */
final class EntityCaps
{
    public const MAX_ENTITIES = 20;

    public const MAX_ENTITY_BYTES = 2048;

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return list<array<string, mixed>>
     */
    public static function apply(array $entities): array
    {
        $capped = [];
        foreach (array_slice($entities, 0, self::MAX_ENTITIES) as $entity) {
            while (strlen((string) json_encode($entity)) > self::MAX_ENTITY_BYTES) {
                // Trim the longest string field until the entity fits.
                $longest = null;
                $longestLen = 0;
                foreach ($entity as $key => $value) {
                    if (is_string($value) && strlen($value) > $longestLen) {
                        $longest = $key;
                        $longestLen = strlen($value);
                    }
                }
                if ($longest === null || $longestLen === 0) {
                    $entity = ['label' => mb_substr((string) ($entity['label'] ?? ''), 0, 200)];
                    break;
                }
                $entity[$longest] = mb_substr((string) $entity[$longest], 0, max(1, (int) ($longestLen / 2)));
            }
            $capped[] = $entity;
        }

        return $capped;
    }
}
