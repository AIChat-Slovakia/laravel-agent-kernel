<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

use App\Models\AiEmployee;
use App\Models\EmployeeWorkspaceFile;
use App\Services\Workspace\WorkspaceContentRepository;
use App\Services\Workspace\WorkspacePlaceholders;
use Illuminate\Support\Facades\File;

/**
 * Seeds the per-agent editable files (ADR-0024 §16). Platform placeholders
 * ({brand_name}, {operating_timezone}, …) render ONCE here, at seed — after
 * that the bodies are agent/user-owned and never re-substituted (ADR §5).
 *
 * MEMORY.md deliberately has no template: cross-turn memory is net-new for
 * the Laravel runtime (the VM strips it on every boot today, ADR §10).
 */
final class WorkspaceFileSeeder
{
    private const TEMPLATED = ['soul' => 'SOUL.md', 'identity' => 'IDENTITY.md', 'user' => 'USER.md'];

    public function __construct(
        private readonly WorkspacePlaceholders $placeholders,
        private readonly ?string $templateRoot = null,
    ) {}

    /**
     * Idempotent: existing rows (including agent edits) are never touched.
     */
    public function seed(AiEmployee $employee): void
    {
        $map = $this->map($employee);

        foreach (EmployeeWorkspaceFile::NAMES as $name) {
            $employee->workspaceFiles()->firstOrCreate(
                ['name' => $name],
                ['body' => $this->templateBody($name, $map), 'updated_by' => 'platform'],
            );
        }
    }

    /**
     * Wave-migration seed path (R6): VM-exported bodies land VERBATIM — no
     * substitution, the VM already rendered its placeholders years of edits
     * ago. Files the export doesn't carry fall back to templates.
     *
     * @param  array<string, string>  $bodies  keyed by file name (soul|identity|user|memory)
     */
    public function forMigratedAgent(AiEmployee $employee, array $bodies): void
    {
        $map = $this->map($employee);

        foreach (EmployeeWorkspaceFile::NAMES as $name) {
            $employee->workspaceFiles()->firstOrCreate(
                ['name' => $name],
                array_key_exists($name, $bodies)
                    ? ['body' => $bodies[$name], 'updated_by' => 'platform']
                    : ['body' => $this->templateBody($name, $map), 'updated_by' => 'platform'],
            );
        }
    }

    /** @param array<string, string> $map */
    private function templateBody(string $name, array $map): string
    {
        $template = self::TEMPLATED[$name] ?? null;
        if ($template === null) {
            return '';
        }

        $path = ($this->templateRoot ?? base_path(WorkspaceContentRepository::SUBPATH.'/workspace')).'/'.$template;
        $body = File::exists($path) ? (string) File::get($path) : '';

        return strtr($body, $map);
    }

    /** @return array<string, string> */
    private function map(AiEmployee $employee): array
    {
        // Empty values stay literal tokens (same rule as the VM substitution).
        return array_filter(
            $this->placeholders->workspaceMap($employee),
            fn ($value): bool => $value !== '',
        );
    }
}
