<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Models\ChatConversation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * Tick one todo off the conversation's goal (ADR-0024 §11). Paired with
 * `create_goal`: create_goal sets the goal sentence + the checklist once;
 * `update_todo` flips a single item to done as that step completes, matched by
 * its text — so the agent never resends the whole list (the fragile path the
 * old fold-and-resend pattern forced). It is silent: no timeline block, it only
 * moves the goal card. Laravel-native cohort only.
 */
final class UpdateTodoTool implements Tool
{
    public function __construct(private readonly ?ChatConversation $conversation) {}

    public function name(): string
    {
        return 'update_todo';
    }

    public function description(): string
    {
        return 'Tick a todo on the current goal off as you finish that step. Match it by its text; '
            .'call this the moment a step completes, one item at a time. Do not resend the whole '
            .'checklist and do not restate the goal — this just moves the checklist forward.';
    }

    public function handle(ToolRequest $request): string
    {
        $needle = trim((string) $request['todo']);
        if ($needle === '') {
            return 'Refused: todo text is required.';
        }

        $state = is_array($this->conversation?->goal_state) ? $this->conversation->goal_state : [];
        $todos = is_array($state['todos'] ?? null) ? $state['todos'] : [];
        if ($todos === []) {
            return 'Refused: no goal with todos is set yet. Call create_goal first.';
        }

        /** @var list<array<string, mixed>> $todoRows */
        $todoRows = $todos;
        $target = self::match($todoRows, $needle);
        if ($target === null) {
            return "Refused: no todo matches \"{$needle}\".";
        }

        $todos[$target]['done'] = true;
        $state['todos'] = $todos;
        $state['updated_at'] = now()->toIso8601String();
        $this->conversation?->forceFill(['goal_state' => $state])->save();

        $open = count(array_filter($todos, fn (array $t): bool => ! ($t['done'] ?? false)));

        return "Ticked: {$todos[$target]['text']}. {$open} open todo(s).";
    }

    /**
     * Resolve the todo the agent named. Prefers an open (not-done) match so
     * ticking advances the list; exact match (trimmed, case-insensitive) wins,
     * then a substring either way. Returns the index, or null if nothing matches.
     *
     * @param  list<array<string, mixed>>  $todos
     */
    private static function match(array $todos, string $needle): ?int
    {
        $n = mb_strtolower($needle);
        $doneFallback = null;

        foreach ($todos as $i => $todo) {
            $text = mb_strtolower(trim((string) ($todo['text'] ?? '')));
            if ($text === '') {
                continue;
            }
            $hit = $text === $n || str_contains($text, $n) || str_contains($n, $text);
            if (! $hit) {
                continue;
            }
            if (! ($todo['done'] ?? false)) {
                return $i; // prefer the open item being completed
            }
            $doneFallback ??= $i; // already done, but a valid (idempotent) match
        }

        return $doneFallback;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'todo' => $schema->string()
                ->description('The text of the todo to tick off, as written in create_goal (a close match is fine).')
                ->required(),
        ];
    }
}
