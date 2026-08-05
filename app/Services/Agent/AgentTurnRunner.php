<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\AgentTurnProducer;
use App\Contracts\TracksSideEffects;
use App\Contracts\TracksUsage;
use App\Models\AiEmployee;
use App\Services\AgentRuntime\LlmProviderFactory;
use App\Services\Billing\TurnUsage;
use App\Support\Dashes;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;

/**
 * The in-process chat-turn producer (ADR-0024 §1/§2/§45 — the keystone):
 * runs one streamed laravel/ai turn against LiteLLM for a runtime=laravel
 * employee and translates SDK stream events into the FROZEN vocabulary
 * ChatTurnRunner's reducer and the browser already speak. ADR-0019 stays
 * exactly as-is — this class replaces only what the VM gateway produced.
 *
 * History: the ConversationMemory window (15 turns / 60k tokens, rolling
 * summary ahead of it) straight from chat_messages — app-owned;
 * RemembersConversations deliberately unused (ADR §8, §10).
 */
final class AgentTurnRunner implements AgentTurnProducer, TracksSideEffects, TracksUsage
{
    /** Token usage of the most recent turn (ENG-619), or null before any run. */
    private ?TurnUsage $lastTurnUsage = null;

    /** Run id (chatcmpl_…) of the in-flight turn, for observability linkage (ENG-620). */
    private ?string $currentRunId = null;

    /** block id => start time (microtime), for per-tool latency (ENG-620). */
    private array $toolStartedAt = [];

    /** block id => full tool arguments captured at tool_start (ENG-620). */
    private array $toolArgs = [];

    /** Visible (forwarded) events this call — gates the overflow retry. */
    private int $visibleEvents = 0;

    /** The conversation of the in-flight call (tool construction). */
    private ?\App\Models\ChatConversation $currentConversation = null;

    /** Whether the in-flight call observed a side-effecting tool start (ADR §4 retry policy). */
    private bool $sideEffectsThisCall = false;

    /** Tool steps used this attempt (ToolCall events). */
    private int $stepsUsed = 0;

    /** name => hasSideEffects for the current attempt's tool set. */
    private array $toolSideEffects = [];

    /** name => PresentsEntities for the current attempt's tool set (ADR §43). */
    private array $toolPresenters = [];

    /** name => ReportsFailure: tools that red the row on a non-throwing failure. */
    private array $toolFailureReporters = [];

    /** name => DeliversFile for the current attempt's tool set (ADR §40). */
    private array $toolFileDeliverers = [];

    /** The employee of the in-flight call — used to sign file-block URLs. */
    private ?AiEmployee $currentEmployee = null;

    /**
     * One tool-call ceiling for every top-level turn — direct webchat and
     * background/queued runs share it, hardcoded (not env-tunable). A single
     * number keeps the two paths from diverging: an ask that a background run
     * can finish shouldn't dead-end when the same user types it into chat.
     * Nested subtasks keep their own smaller budget (they run inside a turn
     * and share the parent's clock).
     */
    public const TURN_MAX_STEPS = 80;

    /** Hard bounds for the in-flight call (set per profile). */
    private int $maxSteps = 0;

    private float $deadline = 0.0;

    /** Whether the employee wants reasoning streamed as thinking (ENG, ADR §22). */
    private bool $reasoningVisible = true;

    /** Whether only the final answer posts — interim text is dropped (ADR §22). */
    private bool $finalMessageOnly = true;

    public function __construct(
        private readonly LlmProviderFactory $providers,
        private readonly ContextBuilder $context,
        private readonly ToolRegistry $tools,
        private readonly ConversationMemory $memory,
        private readonly ObservabilityRecorder $observability,
    ) {}

    public function chatStream(AiEmployee $employee, string $message, array $opts, callable $onEvent): string
    {
        // Billing suspension is the only runtime "stopped" state (ENG-622): a
        // suspended agent refuses every turn — interactive and background — with
        // a friendly, retryable message (surfaced as a client error, not a crash).
        if ($employee->runtime_suspended_at !== null) {
            throw new \RuntimeException('Your agent is paused — you’re out of credits. Top up to start it again.');
        }

        try {
            $provider = $this->providers->providerFor($employee);
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage(), previous: $e);
        }

        $conversation = $this->conversationFor($employee, $opts['sessionKey'] ?? null);
        $this->currentConversation = $conversation;
        $window = $conversation !== null
            ? $this->memory->window($conversation)
            : ['messages' => [], 'evicted' => false, 'evictedThroughId' => null];

        $attachments = array_map(
            fn (string $dataUrl): Base64Image => $this->toImage($dataUrl),
            $opts['images'] ?? [],
        );
        $tailState = $conversation !== null ? $this->tailStateFor($conversation) : [];
        $system = $opts['system'] ?? $this->context->build($employee, $tailState)['system'];
        $model = $opts['model'] ?? $this->providers->modelFor($employee);

        $this->visibleEvents = 0;
        $this->sideEffectsThisCall = false;
        $this->lastTurnUsage = null;
        $this->currentRunId = null;
        $this->toolStartedAt = [];
        $this->toolArgs = [];
        // Reasoning/interim visibility (ADR §22). For gpt-5.x the reasoning
        // summary is already gated at the request (LlmProviderFactory only asks
        // for it when visible); this suppresses thinking for models that stream
        // reasoning_content unconditionally (e.g. qwen). final_message_only
        // drops interim text so only the final answer remains.
        $this->reasoningVisible = $employee->reasoningVisibility() === 'streamed';
        $this->finalMessageOnly = $employee->finalMessageOnly();

        // Reliability bounds (ADR §4): profile-dependent (chat by default;
        // AgentTurnJob passes 'queued'/'subtask').
        $profile = (string) ($opts['limits_profile'] ?? 'chat');
        // Chat and queued share ONE hardcoded step ceiling (see TURN_MAX_STEPS);
        // only a nested subtask draws down a separate, smaller budget.
        $this->maxSteps = $profile === 'subtask'
            ? (int) config('agents.limits.subtask_max_steps')
            : self::TURN_MAX_STEPS;
        $wallSeconds = (int) config($profile === 'chat' ? 'agents.limits.chat_wall_seconds' : 'agents.limits.queued_wall_seconds');
        $this->deadline = microtime(true) + $wallSeconds;
        // Shared scoped clock: nested subtasks inherit the parent's
        // remaining budget (ADR §6).
        app(TurnClock::class)->startTurn($this->deadline);
        // Fresh open-web fetch + search budgets for the turn (ADR §39).
        app(\App\Services\AgentRuntime\WebFetchBudget::class)->reset();
        app(\App\Services\AgentRuntime\WebSearchBudget::class)->reset();

        try {
            // Mid-turn overflow is handled at the source now (ENG-699): the
            // reasoning gateway's 4-tier context guard steers, then clears the
            // oldest tool-result CONTENTS, keeping the turn under budget without
            // shedding conversation history. The old reactive halved-window
            // retry (which shed history — the wrong lever) is gone; a genuine
            // overflow the guard can't absorb surfaces as TurnLimitExceeded below.
            $full = $this->attempt($employee, $message, $attachments, $provider, $model, $system, $window['messages'], $onEvent);
        } catch (\Throwable $e) {
            $mapped = $this->providers->mapTransportError($e);

            $recognized = $mapped instanceof \App\Exceptions\LlmKeyBlockedException
                || $mapped instanceof \App\Exceptions\LlmRateLimitedException
                || $mapped instanceof \App\Exceptions\TurnLimitExceededException;

            // Observability (ENG-620): the generic branch below collapses the
            // real transport failure into a user-safe message, and ChatTurnRunner
            // treats the resulting RuntimeException as a "client error" — so it
            // skips report(). Without this line a proxy 5xx / read-timeout leaves
            // zero trace (no status, no body, no snapshot). Log the underlying
            // cause here, at the one point that still holds it, before it's
            // wrapped away — so a swallowed turn failure is diagnosable.
            Log::warning('AgentTurnRunner — LLM transport error reaching agent.', [
                'employee_id' => $employee->id,
                'run_id' => $this->currentRunId,
                'provider' => $provider,
                'model' => $model,
                'mapped_as' => $recognized ? class_basename($mapped) : 'generic',
                ...$this->transportErrorContext($mapped),
            ]);

            throw new \RuntimeException(
                $recognized
                    ? $mapped->getMessage()
                    : 'Something went wrong reaching your agent. Please try again.',
                previous: $mapped,
            );
        }

        // Turn survived; if this turn's window evicted turns the summary
        // doesn't cover, refresh it off-request (cost guard lives in the
        // eviction check itself).
        if ($conversation !== null && $window['evicted']) {
            \App\Jobs\SummarizeConversation::dispatch($conversation->id)->afterCommit();
        }

        return $full;
    }

    /**
     * Diagnosable bits of a transport error for the log: HTTP status + a
     * truncated response body when the SDK surfaced an HTTP response, otherwise
     * just the class + message. Bodies are clipped so a large provider error
     * payload never bloats the log line.
     *
     * @return array<string, scalar|null>
     */
    private function transportErrorContext(\Throwable $e): array
    {
        $ctx = [
            'exception' => $e::class,
            'error' => Str::limit($e->getMessage(), 500),
        ];

        if ($e instanceof RequestException) {
            $ctx['http_status'] = $e->response->status();
            $ctx['body'] = Str::limit($e->response->body(), 500);
        }

        return $ctx;
    }

    /**
     * One streamed attempt: build the agent, run the loop, translate events.
     *
     * @param  list<Base64Image>  $attachments
     * @param  list<\Laravel\Ai\Messages\Message>  $history
     */
    private function attempt(
        AiEmployee $employee,
        string $message,
        array $attachments,
        string $provider,
        string $model,
        string $system,
        array $history,
        callable $onEvent,
    ): string {
        $this->currentEmployee = $employee;
        $tools = $this->tools->for($employee, $this->currentConversation);
        $this->toolSideEffects = [];
        $this->toolPresenters = [];
        $this->toolFileDeliverers = [];
        $this->toolFailureReporters = [];
        foreach ($tools as $tool) {
            $name = \Laravel\Ai\Tools\ToolNameResolver::resolve($tool);
            $this->toolSideEffects[$name] =
                ! $tool instanceof \App\Contracts\DeclaresSideEffects || $tool->hasSideEffects();
            if ($tool instanceof \App\Contracts\PresentsEntities) {
                $this->toolPresenters[$name] = $tool;
            }
            if ($tool instanceof \App\Contracts\DeliversFile) {
                $this->toolFileDeliverers[$name] = $tool;
            }
            if ($tool instanceof \App\Contracts\ReportsFailure) {
                $this->toolFailureReporters[$name] = $tool;
            }
        }
        $this->stepsUsed = 0;

        $agent = new RuntimeAgent(
            instructions: $system,
            history: $history,
            tools: $tools,
            maxSteps: $this->maxSteps + 1,
        );

        $full = '';
        $emittedRun = false;
        $thinkingOpen = false;
        /** @var list<string> $openToolIds FIFO for providers/fakes that omit call ids */
        $openToolIds = [];

        // Per-turn billing accounting (ENG-619): one LLM call per StreamStart,
        // the accumulated token usage on the single terminal StreamEnd.
        $callCount = 0;
        $usage = new Usage;
        $llmStart = microtime(true);
        // The provider's terminal finish reason (ADR §29 observability). The loop
        // emits one StreamEnd per step; the LAST one carries how the turn actually
        // ended (stop / length / tool_calls / content_filter). Keeping it is what
        // makes an empty-final turn diagnosable after the fact (2026-07-15).
        $finishReason = null;
        // Per-generation trace (2026-07-15 diagnosis): the count of tool calls the
        // SDK actually FINALIZED (emitted as ToolCall events) on each generation.
        // The SDK emits one StreamStart per generation but only one StreamEnd for
        // the whole turn, so we roll the count at each StreamStart boundary. The
        // dead-end we're hunting is a turn that ends `finish_reason=tool_calls`
        // whose LAST generation finalized ZERO tool calls (model asked to continue,
        // the loop had nothing to run) — it shows up as a trailing `0` in the trace
        // while earlier generations show N>0. Logged only for the anomaly (empty
        // final text) or under the debug flag, so healthy turns stay quiet.
        $genToolCounts = [];
        $stepToolCalls = 0;

        foreach ($agent->stream($message, $attachments, provider: $provider, model: $model) as $event) {
            if ($event instanceof StreamStart) {
                if ($callCount > 0) {
                    $genToolCounts[] = $stepToolCalls;
                }
                $callCount++;
                $stepToolCalls = 0;
            }
            if ($event instanceof StreamEnd) {
                $usage = $usage->add($event->usage);
                $finishReason = $event->reason;
            }
            // Hard bounds first (ADR §4): a breach fails visibly, and a step
            // breach is checked BEFORE the tool would execute.
            if (microtime(true) > $this->deadline) {
                throw new \App\Exceptions\TurnLimitExceededException(
                    'This turn hit its time limit and was stopped — ask again to continue where it left off.',
                );
            }
            if ($event instanceof ToolCall) {
                $this->stepsUsed++;
                $stepToolCalls++;
                if ($this->stepsUsed > $this->maxSteps) {
                    throw new \App\Exceptions\TurnLimitExceededException(
                        'This turn hit its step limit and was stopped — break the task into smaller pieces.',
                    );
                }
                // Conservative: mark at observation — the tool runs as soon as
                // the loop advances, so a later failure means it may have run.
                if ($this->toolSideEffects[$event->toolCall->name] ?? true) {
                    $this->sideEffectsThisCall = true;
                }
                // final_message_only: any text emitted before this tool was
                // interim narration, not the answer — drop it from the flattened
                // answer text (the reducer drops its block on tool_start to
                // match). The final answer is whatever text follows the LAST
                // tool. Goal writes are tools too, but the reducer keeps goal
                // blocks; a goal is never preceded by answer text in practice.
                if ($this->finalMessageOnly) {
                    $full = '';
                }
            }

            // Run id first, whatever the first SDK event is — the rows are
            // stamped immediately so reconciler joins work mid-turn.
            if (! $emittedRun) {
                $emittedRun = true;
                $id = $event instanceof StreamStart && $event->id !== ''
                    ? $event->id
                    : 'chatcmpl_'.str_replace('-', '', (string) \Illuminate\Support\Str::uuid());
                $this->currentRunId = $id;
                $onEvent(['type' => 'run', 'id' => $id]);
            }

            match (true) {
                $event instanceof ReasoningDelta => $this->emitThinking($onEvent, $event->delta, $thinkingOpen),
                $event instanceof ReasoningEnd => $this->closeThinking($onEvent, $thinkingOpen),
                $event instanceof TextDelta => $this->emitText($onEvent, $event->delta, $full, $thinkingOpen),
                $event instanceof ToolCall => $this->emitToolStart($onEvent, $event, $openToolIds),
                $event instanceof ToolResult => $this->emitToolEnd($onEvent, $event, $openToolIds),
                default => null,
            };
        }

        // Roll in the final generation's finalized-tool-call count (there is no
        // trailing StreamStart to flush it).
        if ($callCount > 0) {
            $genToolCounts[] = $stepToolCalls;
        }

        // Last attempt wins: an overflow-retry re-runs the turn, so its usage
        // (not the aborted first pass) is what actually reached the provider.
        $this->lastTurnUsage = TurnUsage::fromSdkUsage($usage, $callCount, $model);

        // Step-trace instrumentation (2026-07-15): surface the per-generation
        // finalized-tool-call counts for the turns we're diagnosing — the
        // empty-final ones — so a dead-end (final generation finalizing 0 tool
        // calls while ending `tool_calls`) is visible in the logs without another
        // provider round-trip. Debug flag opts a healthy agent in too. Cheap; a
        // single structured line.
        if (trim($full) === '' || $employee->hasObservabilityDebug()) {
            Log::warning('AgentTurnRunner — step trace.', [
                'employee_id' => $employee->id,
                'run_id' => $this->currentRunId,
                'model' => $model,
                'final_finish_reason' => $finishReason,
                'generations' => $callCount,
                'text_len' => strlen($full),
                'tool_calls_per_generation' => $genToolCounts,
            ]);
        }

        // LLM-call detail for debugging (ENG-620). Best-effort inside the
        // recorder; keyed to the turn's assistant row by run id.
        $this->observability->recordLlmCall(
            employee: $employee,
            runId: $this->currentRunId,
            model: $model,
            usage: $this->lastTurnUsage,
            latencyMs: (int) round((microtime(true) - $llmStart) * 1000),
            system: $system,
            responseText: $full,
            finishReason: $finishReason,
        );

        // Dead-end guard (2026-07-15): a turn that ended with NO answer, whose
        // final generation finalized ZERO tool calls while the finish reason was
        // `tool_calls`, after earlier generations DID run tools, is the signature
        // of a rejected final step — the model asked to continue but its response
        // came back failed (observed: Azure `context_length_exceeded` once the
        // accumulated tool output overflowed the window). The SDK swallows that
        // failed response (no throw) and the loop breaks empty. Surface it as a
        // real, correctly-labelled failure instead of a silent empty turn, so the
        // side-effect-aware retry engages and the reason is legible — rather than
        // the generic `empty-final-message`. Only fires on this precise shape.
        //
        // ⚠️ Precondition: this guard is only as alive as $finishReason. A provider
        // that cannot report `tool_calls` disables it silently — which is exactly
        // what opting an agent onto the ChatGPT/Codex seat did (ENG-941: the seat's
        // terminal `response.completed` carries an empty `output`, so laravel/ai
        // mapped every turn to `unknown`). OpenAiReasoningGateway::extractFinishReason
        // repairs that, and AgentTurnRunnerSeatFinishReasonTest pins this guard
        // firing on the seat's shape. Add a model family, check that first.
        $lastGenTools = $genToolCounts === [] ? null : $genToolCounts[array_key_last($genToolCounts)];
        if (trim($full) === '' && $finishReason === 'tool_calls' && $lastGenTools === 0 && array_sum($genToolCounts) > 0) {
            throw new \App\Exceptions\TurnLimitExceededException(
                'The model rejected this turn\'s final step — most often the turn outgrew the model\'s '
                .'context window mid-run. Nothing was delivered; it will retry on the next run.',
            );
        }

        return $full;
    }

    public function lastTurnUsage(): ?TurnUsage
    {
        return $this->lastTurnUsage;
    }

    /**
     * Whether the last chatStream() call observed a side-effecting tool —
     * the ADR §4 retry policy input (AgentTurnJob may only auto-retry a
     * failed turn when this is false).
     */
    public function lastTurnHadSideEffects(): bool
    {
        return $this->sideEffectsThisCall;
    }

    /**
     * The conversation's goal/todo state formatted for the context tail
     * (ADR §11) — {goal: string, todos: "[x] done item\n[ ] open item"}.
     *
     * @return array{goal?: string, todos?: string}
     */
    public function tailStateFor(\App\Models\ChatConversation $conversation): array
    {
        /** @var array<string, mixed> $state */
        $state = is_array($conversation->goal_state) ? $conversation->goal_state : [];
        $goal = trim((string) ($state['goal'] ?? ''));
        if ($goal === '') {
            return [];
        }

        $lines = [];
        foreach (is_array($state['todos'] ?? null) ? $state['todos'] : [] as $todo) {
            if (! is_array($todo) || ! isset($todo['text'])) {
                continue;
            }
            $lines[] = (($todo['done'] ?? false) ? '[x] ' : '[ ] ').$todo['text'];
        }

        return array_filter(['goal' => $goal, 'todos' => implode("\n", $lines)]);
    }

    private function conversationFor(AiEmployee $employee, ?string $sessionKey): ?\App\Models\ChatConversation
    {
        if ($sessionKey === null || $sessionKey === '') {
            return null;
        }

        return $employee->chatConversations()->where('session_key', $sessionKey)->first();
    }

    /**
     * The conversation's memory window as SDK messages, oldest first
     * (ConversationMemory owns the 15-turn/60k-token policy).
     *
     * @return list<\Laravel\Ai\Messages\Message>
     */
    public function historyFor(AiEmployee $employee, ?string $sessionKey): array
    {
        $conversation = $this->conversationFor($employee, $sessionKey);

        return $conversation === null ? [] : $this->memory->window($conversation)['messages'];
    }

    /** @param list<string> $openToolIds */
    private function emitToolStart(callable $onEvent, ToolCall $event, array &$openToolIds): void
    {
        $this->visibleEvents++;
        // Some providers/fakes omit call ids; synthesize one and pair the
        // matching result FIFO — the reducer keys start/end on this id.
        $id = $event->toolCall->id !== ''
            ? $event->toolCall->id
            : 'tool_'.str_replace('-', '', (string) \Illuminate\Support\Str::uuid());
        $openToolIds[] = $id;

        // Detail capture (ENG-620): stash the full args + start time so the
        // tool_end can write the tool-run row keyed to this block id.
        $this->toolStartedAt[$id] = microtime(true);
        $this->toolArgs[$id] = $event->toolCall->arguments;

        // Goal writes carry the goal TEXT as the query — that string becomes
        // the goal block's body in the reducer (VM parity).
        $query = \App\Services\Chat\ChatTurnRunner::isGoalWrite($event->toolCall->name)
            ? (string) ($event->toolCall->arguments['goal'] ?? '')
            : $this->queryFor($event->toolCall->name, $event->toolCall->arguments);

        $onEvent([
            'type' => 'tool_start',
            'id' => $id,
            'name' => $event->toolCall->name,
            // The action-dispatched tools ({action, params}) carry their action
            // here so the chat can label/branch on it (creator-sourcing's
            // find_creators vs profile_brief vs audience_geography).
            'action' => is_string($event->toolCall->arguments['action'] ?? null)
                ? $event->toolCall->arguments['action']
                : null,
            'query' => $query,
        ]);
    }

    /** @param list<string> $openToolIds */
    private function emitToolEnd(callable $onEvent, ToolResult $event, array &$openToolIds): void
    {
        $id = $event->toolResult->id;
        if ($id === '' || ! in_array($id, $openToolIds, true)) {
            $id = array_shift($openToolIds) ?? '';
        } else {
            $openToolIds = array_values(array_diff($openToolIds, [$id]));
        }

        $decoded = $this->decodedResult($event);

        // Red on a thrown failure — OR on a logical failure a tool reports in its
        // returned result without throwing (ADR §43: a failure is a STATUS, never
        // display text). A tool whose primary job succeeded but whose best-effort
        // side-effect failed does NOT implement ReportsFailure, so it stays green.
        $reporter = $this->toolFailureReporters[$event->toolResult->name] ?? null;
        $reportedFailure = $reporter !== null && $decoded !== null && $reporter->failed($decoded);
        $status = ($event->successful && ! $reportedFailure) ? 'done' : 'error';

        $onEvent([
            'type' => 'tool_end',
            'id' => $id,
            'status' => $status,
            'entities' => $decoded !== null ? $this->entitiesForDecoded($event->toolResult->name, $decoded) : [],
        ]);

        // Tool-run detail (ENG-620): full args + raw result, keyed to this block
        // id, so the slim `entities` in the block have a debuggable counterpart.
        if ($this->currentEmployee !== null) {
            $startedAt = $this->toolStartedAt[$id] ?? null;
            $this->observability->recordToolRun(
                employee: $this->currentEmployee,
                runId: $this->currentRunId,
                blockId: $id,
                toolName: $event->toolResult->name,
                status: $status,
                args: is_array($this->toolArgs[$id] ?? null) ? $this->toolArgs[$id] : [],
                result: $event->toolResult->result,
                latencyMs: $startedAt !== null ? (int) round((microtime(true) - $startedAt) * 1000) : 0,
            );
        }
        unset($this->toolStartedAt[$id], $this->toolArgs[$id]);

        $this->emitFileIfDelivered($onEvent, $event->toolResult->name);
    }

    /**
     * When the tool that just settled delivered a file (ADR §40), emit a
     * durable `file` event: the storage path (re-signable) plus a fresh signed
     * download URL for the live stream. Fired after tool_end so the file card
     * lands right below its tool row.
     */
    private function emitFileIfDelivered(callable $onEvent, string $toolName): void
    {
        $deliverer = $this->toolFileDeliverers[$toolName] ?? null;
        $file = $deliverer?->deliveredFile();
        if ($file === null || $this->currentEmployee === null) {
            return;
        }

        $onEvent([
            'type' => 'file',
            'id' => 'file_'.str_replace('-', '', (string) \Illuminate\Support\Str::uuid()),
            'name' => $file['name'],
            'size' => $file['size'],
            'path' => $file['path'],
            'url' => app(\App\Services\Agent\AgentFileStore::class)->signedDownloadUrl($this->currentEmployee, $file['path']),
        ]);
    }

    /**
     * The tool's result decoded to an array, or null when it isn't array-shaped
     * (a plain string/error). Shared by the entity projection (ADR §43) and the
     * failure check so both read the same value.
     *
     * @return array<string, mixed>|null
     */
    private function decodedResult(ToolResult $event): ?array
    {
        $raw = $event->toolResult->result;
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return list<array<string, mixed>>
     */
    private function entitiesForDecoded(string $toolName, array $decoded): array
    {
        return ($this->toolPresenters[$toolName] ?? null)?->toEntities($decoded) ?? [];
    }

    private function emitThinking(callable $onEvent, string $delta, bool &$thinkingOpen): void
    {
        // Reasoning hidden: swallow the deltas (the model still reasoned, we
        // just don't narrate it). Nothing opens, so closeThinking stays a no-op.
        if (! $this->reasoningVisible) {
            return;
        }
        $this->visibleEvents++;
        $thinkingOpen = true;
        $onEvent(['type' => 'thinking', 'delta' => $delta]);
    }

    private function emitText(callable $onEvent, string $delta, string &$full, bool &$thinkingOpen): void
    {
        // Some routes never send ReasoningEnd — close the thinking block at
        // the first answer token so the reducer settles it.
        $this->closeThinking($onEvent, $thinkingOpen);
        $this->visibleEvents++;
        // The one seam for visible answer text: the SSE stream, the block
        // reducer's persisted message and the returned answer all derive from
        // this event, so normalizing here covers all three.
        $delta = Dashes::normalize($delta);
        $full .= $delta;
        $onEvent(['type' => 'text', 'delta' => $delta]);
    }

    private function closeThinking(callable $onEvent, bool &$thinkingOpen): void
    {
        if ($thinkingOpen) {
            $thinkingOpen = false;
            $onEvent(['type' => 'thinking_end']);
        }
    }

    /** Compact human-readable argument summary for the tool row. */
    private function queryFor(string $toolName, array $arguments): ?string
    {
        if ($arguments === []) {
            return null;
        }
        // creator-sourcing renders its own collapsible block, so its running body
        // gets a phrased line rather than raw JSON (the only tool that reads query
        // for display today).
        if ($toolName === 'creator-sourcing') {
            return $this->creatorSourcingQuery($arguments);
        }
        $json = json_encode($arguments, JSON_UNESCAPED_SLASHES);

        return is_string($json) ? mb_substr($json, 0, 300) : null;
    }

    /**
     * A human-readable sentence describing a creator-sourcing call — the body the
     * chat shows while the tool runs. Reads as prose rather than terse fragments,
     * e.g. for `find_creators`:
     *   `Searching for creators on TikTok matching “UGC AI marketing”, 10K–100K
     *    followers, ≥3% engagement, top 10.`
     * and for the single-target reads:
     *   `Analyzing audience geography for @charlidamelio.`
     *   `Checking creator fit for @charlidamelio.`
     * Unset filters are omitted.
     *
     * @param  array<string, mixed>  $arguments  the {action, params} envelope
     */
    private function creatorSourcingQuery(array $arguments): string
    {
        $params = is_array($arguments['params'] ?? null) ? $arguments['params'] : [];
        $action = is_string($arguments['action'] ?? null) ? $arguments['action'] : '';

        $platform = is_string($params['platform'] ?? null) ? strtolower(trim($params['platform'])) : '';
        $platformLabel = $platform !== ''
            ? (['tiktok' => 'TikTok', 'instagram' => 'Instagram'][$platform] ?? ucfirst($platform))
            : '';
        $handle = is_string($params['handle'] ?? null) ? ltrim(trim($params['handle']), '@') : '';
        $query = is_string($params['query'] ?? null) ? trim($params['query']) : '';

        // audience_geography / profile_brief target one creator (handle or user_id):
        // a short "verb for @handle." line.
        if ($action === 'audience_geography' || $action === 'profile_brief') {
            $verb = $action === 'profile_brief' ? 'Checking creator fit' : 'Analyzing audience geography';

            return $verb.($handle !== '' ? ' for @'.$handle : '').'.';
        }

        // find_creators (and any unlabelled call): a search sentence whose filters
        // trail as a comma list.
        $lead = 'Searching for creators';
        if ($platformLabel !== '') {
            $lead .= ' on '.$platformLabel;
        }
        if ($query !== '') {
            $lead .= ' matching “'.$query.'”';
        }

        $filters = [];
        $min = $this->numericArg($params['min_followers'] ?? null);
        $max = $this->numericArg($params['max_followers'] ?? null);
        if ($min !== null || $max !== null) {
            $range = $min !== null && $max !== null
                ? $this->compactNumber($min).'–'.$this->compactNumber($max)
                : ($min !== null ? '≥'.$this->compactNumber($min) : '≤'.$this->compactNumber($max));
            $filters[] = $range.' followers';
        }

        $eng = $this->numericArg($params['min_engagement_rate'] ?? null);
        if ($eng !== null) {
            $filters[] = '≥'.rtrim(rtrim(number_format($eng * 100, 1), '0'), '.').'% engagement';
        }

        $limit = $this->numericArg($params['limit'] ?? null);
        if ($limit !== null) {
            $filters[] = 'top '.(int) $limit;
        }

        return $lead.($filters !== [] ? ', '.implode(', ', $filters) : '').'.';
    }

    private function numericArg(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** 10000 → "10K", 1_500_000 → "1.5M". */
    private function compactNumber(float $n): string
    {
        if ($n >= 1_000_000) {
            return rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.').'M';
        }
        if ($n >= 1_000) {
            return rtrim(rtrim(number_format($n / 1_000, 1), '0'), '.').'K';
        }

        return (string) (int) $n;
    }

    private function toImage(string $dataUrl): Base64Image
    {
        if (preg_match('/^data:(image\/[a-z+.-]+);base64,(.+)$/is', $dataUrl, $m) === 1) {
            return new Base64Image($m[2], $m[1]);
        }

        return new Base64Image($dataUrl, 'image/png');
    }
}
