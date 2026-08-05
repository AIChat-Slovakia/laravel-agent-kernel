<?php

declare(strict_types=1);

namespace App\Services\Chat;

/**
 * ENG-529 tool-visibility policy: which tool invocations the dashboard hides
 * from the chat timeline. Producer-agnostic (ADR-0024 §45) — the same policy
 * applies whether the turn came from the VM gateway or the SDK loop.
 */
final class HiddenTools
{
    /**
     * Low-level primitive tool names (normalized form) that the dashboard
     * hides. Entries are matched exactly or as a leading word ("read" hides
     * "read", "read file"; it never hides "sessions_spawn" or "best_ads").
     *
     * @var list<string>
     */
    private const LOW_LEVEL_TOOLS = [
        'read', 'write', 'edit', 'exec', 'bash', 'shell', 'sh', 'ls', 'cat',
        'grep', 'glob', 'find', 'apply patch', 'str replace', 'str replace editor',
        'multi tool', 'session status', 'view', 'create file', 'insert', 'undo edit',
        // `process` is the interactive-terminal plumbing tool (poll/send-keys on a
        // pty session) — pure infrastructure, never worth showing the user.
        'process',
        // Knowledge-base READS are noise ("Reading the knowledge base",
        // "Searching the knowledge base") — the user cares about writes, not
        // lookups. WRITES (kb_append → "Saving to the knowledge base") stay
        // visible, so use the full two-word forms and never bare `kb`.
        'kb search', 'kb list', 'kb read',
        'hybrid db search', 'hybrid db list', 'hybrid db read',
    ];

    /**
     * Whether a tool name/title is low-level plumbing (file/shell/editor
     * primitives) rather than a platform-level capability worth surfacing.
     * Case-insensitive, separator- and ellipsis-insensitive. Subagent-spawn
     * tools (sessions_spawn, spawn, task, subagent, agent) are deliberately
     * NOT low-level and pass through.
     */
    public static function isLowLevelTool(string $nameOrTitle): bool
    {
        $normalized = self::normalizeToolName($nameOrTitle);
        if ($normalized === '') {
            return false;
        }

        foreach (self::LOW_LEVEL_TOOLS as $deny) {
            if ($normalized === $deny || str_starts_with($normalized, $deny.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a tool name/title for denylist matching: split camelCase, collapse
     * any non-alphanumeric run (dots, underscores, spaces, ellipsis) to a single
     * space, and lowercase.
     */
    private static function normalizeToolName(string $name): string
    {
        $spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name) ?? $name;
        $clean = preg_replace('/[^A-Za-z0-9]+/', ' ', $spaced) ?? $spaced;

        return trim(strtolower($clean));
    }
}
