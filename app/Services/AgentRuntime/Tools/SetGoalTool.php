<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Models\ChatConversation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * The goal tool (ADR-0024 §11, §38). Wire name is `create_goal` — the reducer's
 * goal-block handling (supersede on re-emission) and the skill corpus both key
 * on that exact name, so parity is the name. Sets a plain goal sentence plus the
 * 3–5 concrete steps as a todo checklist (the steps are NOT folded into the goal
 * text — that read badly and left the checklist empty). Called once per task;
 * items are ticked off afterwards with the paired `update_todo` tool, not by
 * resending the list here. State persists on the conversation (goal_state) and
 * rides the context tail next turn.
 */
final class SetGoalTool implements Tool
{
    public function __construct(private readonly ?ChatConversation $conversation) {}

    public function name(): string
    {
        return 'create_goal';
    }

    public function description(): string
    {
        return 'Set (or replace) the goal for this conversation: a plain outcome sentence plus a '
            .'todo checklist of the 3-5 steps. Call it once at the start of any multi-step task; '
            .'tick items off afterwards with update_todo (do not resend this list to tick).';
    }

    public function handle(ToolRequest $request): string
    {
        $goal = trim((string) $request['goal']);
        if ($goal === '') {
            return 'Refused: goal text is required.';
        }

        $todos = [];
        foreach ((array) ($request['todos'] ?? []) as $todo) {
            $text = trim((string) ($todo['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $todos[] = ['text' => $text, 'done' => (bool) ($todo['done'] ?? false)];
        }

        $this->conversation?->forceFill([
            'goal_state' => ['goal' => $goal, 'todos' => $todos, 'updated_at' => now()->toIso8601String()],
        ])->save();

        $open = count(array_filter($todos, fn (array $t): bool => ! $t['done']));

        return "Goal set. {$open} open todo(s).";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'goal' => $schema->string()
                ->description('One plain, user-facing sentence naming the outcome. Do NOT fold the steps into it — put each step in `todos`.')
                ->required(),
            'todos' => $schema->array()
                ->description('The 3-5 concrete steps as a checklist: [{"text": "...", "done": false}, …]. Tick them off as you go with `update_todo`, not by resending this list.'),
        ];
    }
}
