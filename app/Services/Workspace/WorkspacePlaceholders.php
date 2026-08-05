<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Models\AiEmployee;

/**
 * Resolves and applies the per-agent placeholder tokens that workspace content and
 * skill files carry, e.g. `{brand_name}` or an integration's selected account id.
 *
 * Skill files and workspace files draw on slightly different maps:
 * {@see integrationMap()} for skills, {@see workspaceMap()} (integrations plus the
 * agent's own facts) for the workspace tree.
 *
 * ## Why placeholders rather than resolved values on disk
 *
 * Content is stored in TEMPLATE form and substituted at read time. That keeps the
 * on-disk bytes identical for every tenant, which is what makes the content
 * diffable, mergeable and cacheable — resolve at write time instead and every
 * tenant's copy differs, so nothing can be compared or shared.
 *
 * ⚠️ {@see MISSING} is what an unresolved placeholder becomes. Think about how each
 * one reads to a model: "(not connected)" is understood as an absence, but a
 * placeholder replaced with something that looks like a real value is read as one.
 */
final class WorkspacePlaceholders
{
    public const MISSING = '(not connected)';

    /**
     * Integration placeholder map for an employee, e.g. ['{ga4_property_id}' => '123'].
     *
     * @return array<string, string>
     */
    public function integrationMap(AiEmployee $employee): array
    {
        $integrations = $employee->integrations()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn ($i) => $i->provider->value);

        $lookup = function (string $providerValue, string $credKey) use ($integrations): string {
            $integration = $integrations->get($providerValue);
            $value = $integration?->credentials[$credKey] ?? null;

            return $value ?: self::MISSING;
        };

        // One entry per placeholder a skill file may reference. Add yours here as
        // you add providers — an unknown placeholder is left literal, so a skill
        // reaches the model with a bare `{something_id}` in it, which the model will
        // either ignore or, worse, treat as a value to invent.
        return [
            '{example_account_id}' => $lookup('example_calendar', 'account_id'),
        ];
    }

    /**
     * The full placeholder map for WORKSPACE files (soul / identity / user /
     * AGENTS.md): the integration map plus the agent's own facts.
     *
     * Skill files deliberately do NOT get these — they stay on
     * {@see integrationMap()}, so a skill cannot come to depend on a tenant fact
     * that only exists in the workspace layer.
     *
     * @return array<string, string>
     */
    public function workspaceMap(AiEmployee $employee, ?string $operatingTimezone = null): array
    {
        return $this->integrationMap($employee)
            + [
                '{agent_name}' => $employee->name ?: '(unnamed)',
                '{brand_name}' => $employee->user?->brand_name ?: '(unknown)',
                '{brand_url}' => $employee->user?->brand_url ?: '(unknown)',
                '{operating_timezone}' => $operatingTimezone ?: config('app.timezone'),
            ];
    }

    /**
     * Replace placeholder tokens -> values across every .md / .json file under $dir.
     * No-op for keys whose value is empty.
     *
     * @param  array<string, string>  $map
     */
    public function substitute(string $dir, array $map): void
    {
        $map = array_filter($map, fn ($v) => $v !== '');

        if ($map === []) {
            return;
        }

        $this->rewriteFiles($dir, fn (string $c) => strtr($c, $map));
    }

    /**
     * Reverse substitution: collapse resolved values back to their placeholder
     * tokens, so a tree pulled off a live VM (where integration placeholders are
     * already resolved) is normalised back to template form for the merge.
     *
     * Only non-MISSING, non-empty values are reversed (reversing "(not connected)"
     * would be ambiguous and pointless).
     *
     * @param  array<string, string>  $map
     */
    public function normalize(string $dir, array $map): void
    {
        $reverse = [];
        foreach ($map as $placeholder => $value) {
            if ($value === '' || $value === self::MISSING) {
                continue;
            }
            // Longest values first so a substring of one value can't shadow another.
            $reverse[$value] = $placeholder;
        }

        if ($reverse === []) {
            return;
        }

        uksort($reverse, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $this->rewriteFiles($dir, fn (string $c) => strtr($c, $reverse));
    }

    /**
     * Apply a content transform to files under $dir in place.
     *
     * @param  callable(string): string  $transform
     * @param  list<string>|null  $extensions  Limit to these extensions; null = all files.
     */
    private function rewriteFiles(string $dir, callable $transform, ?array $extensions = ['md', 'json']): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            if ($extensions !== null && ! preg_match('/\.('.implode('|', $extensions).')$/i', $path)) {
                continue;
            }
            $content = @file_get_contents($path);
            if ($content === false) {
                continue;
            }
            $replaced = $transform($content);
            if ($replaced !== $content) {
                @file_put_contents($path, $replaced);
            }
        }
    }
}
