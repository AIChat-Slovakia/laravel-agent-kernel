<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Services\Agent\SkillRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * load_skill (ADR-0024 §9, §15): fetch the full body of a skill or action
 * from the repo content by menu name. Errors return as tool TEXT, never
 * exceptions — the model should read "unknown skill" and re-consult the
 * menu, not crash the turn.
 *
 * $allowlist is the per-agent gating hook: null = everything non-retired;
 * a list restricts the loadable names (the R3 tool-registry issue wires the
 * real per-agent filtering).
 */
final class LoadSkillTool implements Tool
{
    /** @param list<string>|null $allowlist */
    public function __construct(
        private readonly SkillRepository $skills,
        private readonly ?array $allowlist = null,
        private readonly string $cohort = 'vm',
    ) {}

    public function name(): string
    {
        return 'load_skill';
    }

    public function description(): string
    {
        return 'load_skill: fetch the full instructions for a skill or capability reference by its menu name. '
            .'Use it before starting any task the skill menu covers.';
    }

    public function handle(ToolRequest $request): string
    {
        $name = (string) $request['skill'];

        if ($this->allowlist !== null && ! in_array($name, $this->allowlist, true)) {
            return "Unknown skill [{$name}] — pick a name from the skill menu.";
        }

        try {
            return $this->skills->body($name, $this->cohort);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'skill' => $schema->string()
                ->description('Skill or capability name exactly as it appears in the skill menu, e.g. "analyzing-competitor-ads".')
                ->required(),
        ];
    }
}
