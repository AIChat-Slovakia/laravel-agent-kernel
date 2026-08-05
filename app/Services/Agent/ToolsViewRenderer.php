<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Enums\IntegrationProvider;
use App\Models\AiEmployee;
use App\Services\AgentTools\AgentToolService;
use Illuminate\Support\Facades\Cache;

/**
 * Renders the agent's TOOLS capability catalog for the ContextBuilder (ENG-622,
 * ADR-0024 §15/§28) — the in-process view that replaced the legacy VM TOOLS.md
 * file. Built from the employee's integration-gated tool surface
 * ({@see AgentToolService::listTools}), so connecting or disconnecting an
 * integration changes it.
 *
 * Cached per employee and invalidated on any integration change (the
 * IntegrationObserver calls {@see forget()}), so the very next turn reflects
 * the new surface without a VM round-trip.
 */
final class ToolsViewRenderer
{
    public function __construct(private readonly AgentToolService $agentTools) {}

    public function render(AiEmployee $employee): string
    {
        return Cache::rememberForever($this->cacheKey($employee), fn (): string => $this->build($employee));
    }

    public function forget(AiEmployee $employee): void
    {
        Cache::forget($this->cacheKey($employee));
    }

    private function cacheKey(AiEmployee $employee): string
    {
        return 'tools_view:'.$employee->id;
    }

    private function build(AiEmployee $employee): string
    {
        $tools = $this->agentTools->listTools($employee);

        $header = 'Your built-in capabilities are always available: knowledge base (append/search/read), '
            .'open-web fetch & search, file delivery, and CSV generation.';

        $sections = [$header];

        if ($tools === []) {
            $sections[] = 'No external integrations are connected yet — connect one to unlock its tools.';
        } else {
            $lines = ['Connected integration tools:'];
            foreach ($tools as $tool) {
                $actions = $tool['actions'] === [] ? '' : ' — '.implode(', ', $tool['actions']);
                $lines[] = "- {$tool['label']} (`{$tool['name']}`){$actions}";
            }
            $sections[] = implode("\n", $lines);
        }

        $available = $this->availableToConnect($employee);
        if ($available !== '') {
            $sections[] = $available;
        }

        return implode("\n\n", $sections);
    }

    /**
     * The "Available to connect" nudge surface: nudgeable integrations the
     * employee hasn't connected, so the agent can suggest them mid-task. Empty
     * string when nothing is connectable (the section is then omitted).
     */
    private function availableToConnect(AiEmployee $employee): string
    {
        $activeValues = $employee->integrations()
            ->where('is_active', true)
            ->pluck('provider')
            ->map(fn ($p) => $p instanceof IntegrationProvider ? $p->value : (string) $p)
            ->all();

        $lines = [];
        $emittedGroups = [];
        foreach (IntegrationProvider::cases() as $provider) {
            if (! $provider->nudgeable()) {
                continue;
            }

            $group = $provider->nudgeGroup();
            if ($group !== null) {
                if (in_array($group, $emittedGroups, true)) {
                    continue;
                }
                $emittedGroups[] = $group;

                $members = array_values(array_filter(
                    IntegrationProvider::cases(),
                    fn (IntegrationProvider $p) => $p->nudgeable() && $p->nudgeGroup() === $group,
                ));

                // Grouped providers are alternatives — one connected means the
                // job is covered, so suppress the whole line.
                foreach ($members as $member) {
                    if (in_array($member->value, $activeValues, true)) {
                        continue 2;
                    }
                }

                $names = implode(' or ', array_map(fn (IntegrationProvider $p) => $p->label(), $members));
                $lines[] = "- {$group} ({$names}) — {$provider->nudgeBlurb()}";

                continue;
            }

            if (in_array($provider->value, $activeValues, true)) {
                continue;
            }

            $lines[] = "- {$provider->label()} — {$provider->nudgeBlurb()}";
        }

        if ($lines === []) {
            return '';
        }

        $url = route('employees.integrations.index', $employee->id, absolute: true);
        $rule = 'Connectors. Available-to-connect = tools not active yet. One fits current work or improves result '
            .'-> mention: one line on unlock + '.$url.'. Needn\'t be blocked. Same connector once per convo max. '
            .'User declines -> drop. Never imply use of connector not under Connected.';

        return "Available to connect (not active yet):\n".implode("\n", $lines)."\n\n".$rule;
    }
}
