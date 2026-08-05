<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\AiEmployee;
use App\Services\Agent\Contracts\ContextSection;
use App\Services\Workspace\WorkspaceContentRepository;
use App\Services\Workspace\WorkspacePlaceholders;
use Illuminate\Support\Facades\File;

/**
 * Assembles the per-turn system prompt (ADR-0024 §8/§9/§15): a STABLE,
 * cacheable prefix followed by a small dynamic tail. Skill bodies and KB
 * content are never inlined — the tail carries the compact skill menu and
 * the KB document index; load_skill / kb tools fetch bodies on demand.
 *
 * Prefix order is frozen (cache-friendliness IS the design):
 *   SOUL → [registered ContextSections] → IDENTITY → USER →
 *   AGENTS.md (placeholders rendered at turn build) → TOOLS view → MEMORY.
 * The prefix/tail split is returned separately so AgentTurnRunner can place
 * a provider cache breakpoint at the boundary the day laravel/ai grows a
 * cache_control writer (Slice-0: none exists in v0.9; OpenAI-family routes
 * cache the byte-stable prefix automatically through LiteLLM).
 *
 * Domain grounding plugs in via {@see ContextSection}, listed in
 * `config('agents.context_sections')` and rendered in declared order right after
 * SOUL — see that contract for why they land there and what they must not emit.
 * None ship registered.
 *
 * Budgets: 24k chars per section, 120k total — the squeeze runs tail-first and
 * never touches SOUL.
 */
final class ContextBuilder
{
    private const SECTION_MAX_CHARS = 24_000;

    private const TOTAL_MAX_CHARS = 120_000;

    public function __construct(
        private readonly WorkspacePlaceholders $placeholders,
        private readonly SkillRepository $skills,
        private readonly ?string $contentRoot = null,
        private readonly ?ToolsViewRenderer $toolsView = null,
    ) {}

    /**
     * @param  array{goal?: string, todos?: string, kb_documents?: list<array{slug: string, title: string}>, tools_view?: string}  $turnState
     * @return array{prefix: string, tail: string, system: string}
     */
    public function build(AiEmployee $employee, array $turnState = []): array
    {
        $files = $employee->workspaceFiles()->get()->keyBy('name');
        $body = fn (string $name): string => (string) ($files[$name]->body ?? '');

        // Ordered [label, content] — the total-budget squeeze cuts from the
        // END backwards, so SOUL (first) is structurally the last to go and
        // the squeeze guard refuses to cut into it at all.
        $sections = [
            ['SOUL', $body('soul')],
            // Host-app domain grounding, right after SOUL so it sits in the
            // squeeze-protected head: grounding that gets trimmed leaves the agent
            // holding instructions that refer to facts it no longer has.
            ...$this->registeredSections($employee),
            ['IDENTITY', $body('identity')],
            ['USER', $body('user')],
            ['WORKSPACE', $this->renderedAgentsMd($employee)],
            // The generated TOOLS view (ENG-622): the employee's live capability
            // catalog, rendered from its integration-gated tool surface. Replaces
            // the old static stub and the VM's TOOLS.md.
            ['TOOLS', (string) ($turnState['tools_view'] ?? ($this->toolsView ?? app(ToolsViewRenderer::class))->render($employee))],
            ['MEMORY', $body('memory')],
        ];

        $tailSections = [
            ['CURRENT GOAL', trim((string) ($turnState['goal'] ?? ''))],
            ['TODOS', trim((string) ($turnState['todos'] ?? ''))],
            ['SKILL MENU', $this->skillMenu($employee)],
            ['KNOWLEDGE BASE INDEX', $this->kbIndex($turnState['kb_documents'] ?? [])],
        ];

        $prefix = $this->concat($sections);
        $tail = $this->concat(array_values(array_filter($tailSections, fn (array $s): bool => $s[1] !== '')));

        [$prefix, $tail] = $this->squeeze($prefix, $tail);

        return ['prefix' => $prefix, 'tail' => $tail, 'system' => $prefix.$tail];
    }

    /**
     * The registered {@see ContextSection} blocks, in declared order, as
     * [label, body] pairs ready for concat().
     *
     * A section that renders '' still returns a pair here; concat() drops it. A
     * section that THROWS is dropped with its error reported — one broken grounding
     * block must not cost the user the whole turn, and a turn that runs with the
     * block missing is at least a turn.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function registeredSections(AiEmployee $employee): array
    {
        $out = [];

        foreach ((array) config('agents.context_sections', []) as $class) {
            if (! is_string($class) || $class === '') {
                continue;
            }

            $section = app($class);
            if (! $section instanceof ContextSection) {
                throw new \InvalidArgumentException(
                    "config('agents.context_sections') entry [{$class}] does not implement ".ContextSection::class.'.',
                );
            }

            try {
                $out[] = [$section->label(), $section->render($employee)];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** @param list<array{0: string, 1: string}> $sections */
    private function concat(array $sections): string
    {
        $out = '';
        foreach ($sections as [$label, $content]) {
            $content = trim($content);
            if ($content === '') {
                continue;
            }
            if (strlen($content) > self::SECTION_MAX_CHARS) {
                $content = substr($content, 0, self::SECTION_MAX_CHARS)."\n…[truncated]";
            }
            $out .= "## {$label}\n\n{$content}\n\n";
        }

        return $out;
    }

    /**
     * Total-budget squeeze: drop chars from the tail first, then from the
     * prefix END backwards — SOUL sits first and is structurally last to go
     * (and the guard below refuses to cut into it at all).
     *
     * @return array{0: string, 1: string}
     */
    private function squeeze(string $prefix, string $tail): array
    {
        $marker = "\n…[truncated]";
        $over = strlen($prefix) + strlen($tail) - self::TOTAL_MAX_CHARS;
        if ($over <= 0) {
            return [$prefix, $tail];
        }

        $cutTail = min($over + strlen($marker), strlen($tail));
        $tail = $cutTail > 0 ? substr($tail, 0, strlen($tail) - $cutTail).$marker : $tail;
        $over = strlen($prefix) + strlen($tail) - self::TOTAL_MAX_CHARS;

        if ($over > 0) {
            // Never cut into SOUL (the first section).
            $soulEnd = strpos($prefix, "\n## ", 4) ?: strlen($prefix);
            $keep = max($soulEnd, strlen($prefix) - $over - strlen($marker));
            $prefix = substr($prefix, 0, $keep).$marker;
        }

        return [$prefix, $tail];
    }

    private function renderedAgentsMd(AiEmployee $employee): string
    {
        // Render the in-process SOP (AGENTS.laravel.md) when present, else the
        // shared AGENTS.md (ADR-0024 §42).
        $dir = $this->contentRoot ?? base_path(WorkspaceContentRepository::SUBPATH.'/workspace');
        $path = $dir.'/AGENTS.md';
        if (File::exists($dir.'/AGENTS.laravel.md')) {
            $path = $dir.'/AGENTS.laravel.md';
        }
        if (! File::exists($path)) {
            return '';
        }

        $map = array_filter(
            $this->placeholders->workspaceMap($employee),
            fn ($value): bool => $value !== '',
        );

        return strtr((string) File::get($path), $map);
    }

    private function skillMenu(AiEmployee $employee): string
    {
        $lines = array_map(
            fn (array $entry): string => "- {$entry['name']} ({$entry['kind']}): {$entry['description']}",
            $this->skills->menu('laravel'),
        );

        return "Call load_skill with a name below BEFORE starting any task it covers.\n"
            .implode("\n", $lines);
    }

    /** @param list<array{slug: string, title: string}> $documents */
    private function kbIndex(array $documents): string
    {
        if ($documents === []) {
            return '';
        }

        $lines = array_map(
            fn (array $doc): string => "- {$doc['slug']}: {$doc['title']}",
            $documents,
        );

        return "Knowledge-base documents (read on demand via the kb tools):\n".implode("\n", $lines);
    }
}
