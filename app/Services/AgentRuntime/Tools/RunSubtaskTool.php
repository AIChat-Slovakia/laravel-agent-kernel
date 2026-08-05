<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Models\ChatConversation;
use App\Services\Agent\ContextBuilder;
use App\Services\Agent\RuntimeAgent;
use App\Services\Agent\ToolRegistry;
use App\Services\Agent\TurnClock;
use App\Services\AgentRuntime\LlmProviderFactory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * run_subtask (ADR-0024 §6): the v1 successor of sessions_spawn/yield —
 * a SEQUENTIAL nested turn, one level deep, exactly the two sanctioned VM
 * shapes (fan-out over items = call it N times; orchestrator→leaf = call it
 * once). The child gets a fresh context (no parent conversation history),
 * the subtask step ceiling, and the PARENT's remaining wall clock via
 * TurnClock. Child tool calls go to the log, never the parent timeline —
 * the tool row is the surface, matching how VM children were invisible.
 * Bus::batch parallelism is deferred by decision, not oversight.
 */
final class RunSubtaskTool implements DeclaresSideEffects, PresentsEntities, Tool
{
    private string $lastTask = '';

    private string $lastStatus = 'not-run';

    public function __construct(
        private readonly AiEmployee $employee,
        private readonly ?ChatConversation $conversation,
    ) {}

    public function name(): string
    {
        return 'run_subtask';
    }

    public function description(): string
    {
        return 'run_subtask: delegate one focused task to a fresh sub-agent and get its final answer back. '
            .'Sequential — call it once per item when fanning out. Sub-agents cannot delegate further.';
    }

    /**
     * Children may run side-effecting tools, so a failed parent turn that
     * spawned must never auto-retry.
     */
    public function hasSideEffects(): bool
    {
        return true;
    }

    public function handle(ToolRequest $request): string
    {
        $task = trim((string) $request['task']);
        if ($task === '') {
            return 'Refused: task text is required.';
        }
        $this->lastTask = $task;

        $clock = app(TurnClock::class);
        if ($clock->expired()) {
            $this->lastStatus = 'failed';

            return 'Subtask refused: the turn is out of time — finish with what you have.';
        }

        try {
            $factory = app(LlmProviderFactory::class);
            $provider = $factory->providerFor($this->employee);
            $model = $factory->modelFor($this->employee);
        } catch (\Throwable $e) {
            $this->lastStatus = 'failed';

            return 'Subtask error: '.$e->getMessage();
        }

        $maxSteps = (int) config('agents.limits.subtask_max_steps');
        $agent = $this->childAgent();

        $full = '';
        $steps = 0;
        try {
            foreach ($agent->stream($task, provider: $provider, model: $model) as $event) {
                // @phpstan-ignore-next-line if.alwaysFalse (time advances between loop iterations)
                if ($clock->expired()) {
                    $this->lastStatus = 'failed';

                    return 'Subtask stopped: the turn hit its time limit mid-subtask. Partial result: '.$full;
                }
                if ($event instanceof ToolCall) {
                    $steps++;
                    if ($steps > $maxSteps) {
                        $this->lastStatus = 'failed';

                        return "Subtask stopped: it hit the {$maxSteps}-step limit. Partial result: ".$full;
                    }
                    // Child activity is observable in logs, invisible in the
                    // parent timeline (VM parity).
                    Log::info('run_subtask — child tool call.', [
                        'employee_id' => $this->employee->id,
                        'tool' => $event->toolCall->name,
                        'step' => $steps,
                    ]);
                }
                if ($event instanceof TextDelta) {
                    $full .= $event->delta;
                }
            }
        } catch (\Throwable $e) {
            $this->lastStatus = 'failed';

            return 'Subtask error: '.$e->getMessage();
        }

        $this->lastStatus = 'done';

        return $full === '' ? '(the subtask produced no answer)' : $full;
    }

    /**
     * The isolated child agent: fresh system prompt (no conversation tail),
     * NO history, and a tool set without run_subtask (one level deep).
     * Public so tests can assert the isolation guarantees structurally.
     */
    public function childAgent(): RuntimeAgent
    {
        $tools = array_values(array_filter(
            app(ToolRegistry::class)->for($this->employee, $this->conversation),
            fn ($tool): bool => ! $tool instanceof self,
        ));

        return new RuntimeAgent(
            instructions: app(ContextBuilder::class)->build($this->employee)['system']
                ."\n\n## SUBTASK\n\nYou are a sub-agent running one focused task. Do it and answer with the result — no preamble.",
            history: [],
            tools: $tools,
            maxSteps: (int) config('agents.limits.subtask_max_steps') + 1,
        );
    }

    public function toEntities(array $result): array
    {
        return [[
            'label' => sprintf('Subtask: %s — %s', mb_substr($this->lastTask, 0, 80), $this->lastStatus),
        ]];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'task' => $schema->string()
                ->description('The complete, self-contained task for the sub-agent (it sees none of this conversation).')
                ->required(),
        ];
    }
}
