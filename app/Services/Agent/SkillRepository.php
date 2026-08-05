<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\Workspace\WorkspaceContentRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Skills/workflows/actions served from repo files at runtime (ADR-0024 §15,
 * §16): versioned by git+deploy, edited once, never copied per agent — the
 * in-process successor of the VM tarball channel.
 *
 * Two content kinds under resources/workspace_content:
 *  - skills/{name}/SKILL.md         (routable skills; frontmatter name+description)
 *  - workspace/actions/{name}.md    (capability references, read on demand)
 *
 * menu() is the compact index injected in the context tail (ADR §9); bodies
 * load on demand via the load_skill tool. Retired content
 * (config agents.retired_skills) is invisible to the Laravel runtime while
 * the files remain shippable to the VM cohort.
 */
final class SkillRepository
{
    public function __construct(
        private readonly WorkspaceContentRepository $content,
        private readonly ?string $rootPath = null,
    ) {}

    /**
     * @param  string  $cohort  'laravel' | 'vm'
     * @return list<array{name: string, kind: string, description: string}>
     */
    public function menu(string $cohort = 'vm'): array
    {
        // Cache per deploy: the content version is the git tree SHA of the
        // workspace-content subtree (same precedent as the VM tar channel).
        $version = $this->content->currentVersion() ?? 'dev';

        /** @var list<array{name: string, kind: string, description: string}> $menu */
        $menu = Cache::remember("agent-skill-menu:{$version}", now()->addDay(), fn (): array => $this->scan());

        $retired = $this->retired();

        return array_values(array_filter($menu, function (array $entry) use ($retired, $cohort): bool {
            if (in_array($entry['name'], $retired, true)) {
                return false;
            }

            // ENG-614: the generated actions/* cards are FOLDED for the laravel
            // cohort — every one is derived from a tool-*/integration-* skill
            // that is already a registered SDK tool + a routable rewritten
            // skill. The VM cohort keeps them (discovered via TOOLS.md).
            if ($cohort === 'laravel' && $entry['kind'] === 'action') {
                return false;
            }

            // The skill MENU is the routing surface: only routable work (task-*
            // and the verb-phrase cluster skills) belongs here. tool-*/integration-*
            // are capabilities, not routes — the ENG-622 TOOLS view is their
            // catalog and load_skill fetches a body on demand by name. Listing all
            // 47 in the menu drowns the ~30 routable tasks and invites the agent to
            // call a raw tool instead of routing to a task. The VM cohort keeps them
            // (its menu is discovered via TOOLS.md, a different surface).
            if ($cohort === 'laravel' && $this->isCapabilityName($entry['name'])) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Full markdown body for a skill or action, by menu name.
     *
     * Cohort fork (ADR-0024 §42): the laravel cohort prefers a sibling
     * `SKILL.laravel.md` / `{name}.laravel.md` when the skill has been
     * rewritten for the in-process idiom, falling back to the shared body
     * otherwise. The VM cohort always reads the shared body, so un-rewritten
     * skills serve both cohorts during the migration.
     *
     * @param  string  $cohort  'laravel' | 'vm'
     *
     * @throws \InvalidArgumentException on unknown, retired, or unsafe names
     */
    public function body(string $name, string $cohort = 'vm'): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $name) !== 1) {
            throw new \InvalidArgumentException("Unsafe skill name [{$name}].");
        }
        if (in_array($name, $this->retired(), true)) {
            throw new \InvalidArgumentException("Unknown skill [{$name}].");
        }

        $skillDir = $this->root()."/skills/{$name}";
        if (File::exists($skillDir.'/SKILL.md')) {
            return (string) File::get($this->cohortVariant($skillDir.'/SKILL.md', $cohort));
        }

        $actionPath = $this->root()."/workspace/actions/{$name}.md";
        if (File::exists($actionPath)) {
            // ENG-614: actions are folded for the laravel cohort — their bodies
            // are VM-idiom curl transport, and the capability lives in the SDK
            // tool + rewritten skill. Refuse the load so the leak can't reopen.
            if ($cohort === 'laravel') {
                throw new \InvalidArgumentException(
                    "Unknown skill [{$name}] — that capability is a built-in tool; pick a name from the skill menu.",
                );
            }

            return (string) File::get($this->cohortVariant($actionPath, $cohort));
        }

        throw new \InvalidArgumentException(
            "Unknown skill [{$name}] — pick a name from the skill menu.",
        );
    }

    /**
     * Resolve the cohort-specific file for a shared path: for the laravel
     * cohort, `foo.md` → `foo.laravel.md` when it exists, else the shared path.
     */
    private function cohortVariant(string $sharedPath, string $cohort): string
    {
        if ($cohort !== 'laravel') {
            return $sharedPath;
        }
        $variant = preg_replace('/\.md$/', '.laravel.md', $sharedPath);
        if ($variant !== null && File::exists($variant)) {
            return $variant;
        }

        return $sharedPath;
    }

    /**
     * A capability skill (a `tool-` or `integration-` prefix) is a built-in tool
     * wrapper, not a routable task — folded out of the laravel routing menu (it
     * stays loadable on demand and listed in the TOOLS view).
     */
    private function isCapabilityName(string $name): bool
    {
        return str_starts_with($name, 'tool-') || str_starts_with($name, 'integration-');
    }

    /** @return list<array{name: string, kind: string, description: string}> */
    private function scan(): array
    {
        $menu = [];

        foreach (File::directories($this->root().'/skills') as $dir) {
            $file = $dir.'/SKILL.md';
            if (! File::exists($file)) {
                continue;
            }
            $menu[] = [
                'name' => basename($dir),
                'kind' => 'skill',
                'description' => $this->description((string) File::get($file)),
            ];
        }

        foreach (File::files($this->root().'/workspace/actions') as $file) {
            // Skip non-md, hidden/partial (_foo.md), and cohort variants
            // (foo.laravel.md) — the variant forks the body, not the menu.
            if ($file->getExtension() !== 'md' || str_starts_with($file->getFilename(), '_') || str_ends_with($file->getFilename(), '.laravel.md')) {
                continue;
            }
            $menu[] = [
                'name' => $file->getFilenameWithoutExtension(),
                'kind' => 'action',
                'description' => $this->description((string) File::get($file->getPathname())),
            ];
        }

        usort($menu, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $menu;
    }

    /**
     * One-line description: frontmatter `description:` when present, else the
     * first non-empty prose line.
     */
    private function description(string $markdown): string
    {
        if (preg_match('/^description:\s*"?(.+?)"?\s*$/m', $markdown, $m) === 1) {
            return trim(stripslashes($m[1]));
        }

        foreach (explode("\n", $markdown) as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_starts_with($line, '---') && ! str_starts_with($line, '#') && ! str_starts_with($line, '<!--')) {
                return $line;
            }
        }

        return '';
    }

    /** @return list<string> */
    private function retired(): array
    {
        return array_values((array) config('agents.retired_skills', []));
    }

    private function root(): string
    {
        return $this->rootPath ?? base_path(WorkspaceContentRepository::SUBPATH);
    }
}
