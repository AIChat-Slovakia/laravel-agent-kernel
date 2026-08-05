<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Ai\Tools\AgentToolAdapter;
use App\Models\AiEmployee;
use App\Models\ChatConversation;
use App\Services\AgentRuntime\Tools\DeliverFileTool;
use App\Services\AgentRuntime\Tools\GenerateCsvTool;
use App\Services\AgentRuntime\Tools\KbAppendTool;
use App\Services\AgentRuntime\Tools\KbListTool;
use App\Services\AgentRuntime\Tools\KbReadTool;
use App\Services\AgentRuntime\Tools\KbSearchTool;
use App\Services\AgentRuntime\Tools\KbWriteTool;
use App\Services\AgentRuntime\Tools\LoadSkillTool;
use App\Services\AgentRuntime\Tools\RunSubtaskTool;
use App\Services\AgentRuntime\Tools\SetGoalTool;
use App\Services\AgentRuntime\Tools\UpdateTodoTool;
use App\Services\AgentRuntime\Tools\WebFetchTool;
use App\Services\AgentRuntime\Tools\WebSearchTool;
use App\Services\AgentTools\AgentToolService;

/**
 * The per-agent SDK tool set (ADR-0024 §5): the always-on platform baseline, plus
 * every integration tool this agent may currently use.
 *
 * The two halves are gated differently, and that difference is the design:
 *
 *  - **Baseline tools** are unconditional. Goal tracking, skills, memory, the open
 *    web, file delivery — none of them depend on a tenant connecting anything, so
 *    gating them would only create states where the agent cannot function.
 *  - **Integration tools** come from {@see AgentToolService::toolsFor()}, which
 *    applies the credential gate. That is the same method the tool-catalog view
 *    reads, deliberately: two independent gates would drift, and the visible
 *    failure would be an agent offered a tool it cannot actually call.
 *
 * Several baseline tools take the conversation. Constructing them per-turn rather
 * than resolving them from the container is what binds them to THIS turn's
 * conversation — a container singleton would carry the first conversation it ever
 * saw into every later turn on the same long-lived worker.
 *
 * @see \App\Services\Agent\ContextBuilder for the prompt side of the same surface
 */
class ToolRegistry
{
    public function __construct(
        private readonly AgentToolService $agentTools,
        private readonly SkillRepository $skills,
    ) {}

    /** @return list<\Laravel\Ai\Contracts\Tool> */
    public function for(AiEmployee $employee, ?ChatConversation $conversation = null): array
    {
        $tools = [
            // Goal + todo state (ADR-0024 §11). update_todo ticks one item off as
            // each step lands — no full-list resend, and silent in the timeline.
            new SetGoalTool($conversation),
            new UpdateTodoTool($conversation),

            // Skills load on demand by name (ADR-0024 §15) — the prompt carries
            // only the menu, never the bodies.
            new LoadSkillTool($this->skills, null, 'laravel'),

            // Nested delegation with its own step budget, sharing this turn's clock.
            new RunSubtaskTool($employee, $conversation),

            // The agent's long-term memory (ADR-0024 §19). Always available: memory
            // is not an integration, and an agent that cannot read its own notes is
            // a worse agent every turn.
            new KbAppendTool($employee),
            new KbWriteTool($employee),
            new KbReadTool($employee),
            new KbListTool($employee),
            new KbSearchTool($employee),

            // Hand generated files to the user (ADR-0024 §40) — the only delivery
            // path out of a turn.
            new DeliverFileTool($employee),
            new GenerateCsvTool($employee),

            // Open web (ADR-0024 §39): budgeted per turn, SSRF-guarded.
            new WebFetchTool,
            new WebSearchTool,
        ];

        foreach ($this->agentTools->toolsFor($employee) as $tool) {
            $tools[] = new AgentToolAdapter(
                $tool,
                $employee,
                $this->agentTools,
                sessionId: $conversation?->session_key,
            );
        }

        return $tools;
    }
}
