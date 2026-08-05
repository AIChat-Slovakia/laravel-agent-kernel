<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Providers;

use App\Exceptions\TurnLimitExceededException;
use Generator;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\OpenAi\OpenAiGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * OpenAI (Responses API) gateway that injects `reasoning: {effort, summary}`
 * into every request from the provider config (ADR-0024 §22/§24).
 *
 * Why this exists: the laravel-native runtime's default `deepseek` driver
 * speaks chat-completions, on which Azure/OpenAI gpt-5.x return only a reasoning
 * TOKEN COUNT — the reasoning SUMMARY is exposed solely via the Responses API
 * (`/v1/responses` + `reasoning.summary`). The retired VM/OpenClaw path used
 * that API, so the switch to `deepseek` silently dropped visible reasoning for
 * the whole OpenAI family. Routing gpt-5.x through this gateway restores it:
 * laravel/ai's OpenAI provider already parses `response.reasoning_summary_text.delta`
 * into ReasoningDelta events — it just never asked for the summary. We ask here.
 *
 * The bare `openai` driver won't do: it never sets `reasoning.summary`, so the
 * model reasons but streams nothing. `isReasoningModel()` (inherited) guards the
 * injection so a non-reasoning OpenAI model is untouched.
 */
final class OpenAiReasoningGateway extends OpenAiGateway
{
    /**
     * Tool-result messages kept verbatim at the tail when Tier 2 clears
     * (ENG-699): the model's most-recent evidence is what it is actively
     * reasoning over, so only OLDER tool output is shed. Everything past this
     * many trailing tool-result messages is clearable, oldest-first.
     */
    public const KEEP_RECENT_TOOL_RESULTS = 3;

    /**
     * Tier 1 nudge injected once when a turn nears its context budget: stop
     * gathering, delegate the rest to run_subtask (fresh context, returns a
     * summary), or answer now. Non-destructive — it only adds a message.
     */
    private const STEER_MESSAGE = "[System] You're near the context budget for this turn. Stop gathering new "
        .'data: delegate any remaining investigation to run_subtask (it runs in a separate context and '
        .'returns a summary), or answer now with what you already have.';

    /**
     * Invocation id of the turn already steered (Tier 1 fires once per turn).
     * A turn's invocation id is stable across its steps, so this de-dupes the
     * nudge without unbounded growth — it just tracks the latest steered turn.
     */
    private ?string $steeredInvocationId = null;

    /**
     * The output item the CURRENT stream last finished — the `item` payload of
     * the last `response.output_item.done` event — or null outside a stream.
     *
     * Exists solely to repair the finish reason on the ChatGPT/Codex seat
     * (ENG-941); see {@see extractFinishReason}. Reset at both ends of
     * {@see processTextStream} so it can never outlive its own stream and
     * repair some later, unrelated response.
     *
     * @var array<string, mixed>|null
     */
    private ?array $lastFinishedOutputItem = null;

    /**
     * Stream idle cutoff (2026-07-17 incident): a competitor-scan turn's final
     * LLM call went silent after its tools finished — no SSE events for ~28
     * minutes — and nothing in-process could preempt the blocked stream read
     * (the runner's wall-clock check only runs when an event arrives), so the
     * job burned its whole 31-minute wall budget holding a background slot,
     * and its batch chain stranded two later competitor scans.
     *
     * `read_timeout` is Guzzle's per-read stream timeout: it aborts the read
     * after `agents.limits.llm_idle_seconds` of BYTE-level silence and
     * surfaces as a transport error → the turn fails fast + visibly through
     * the normal mapTransportError path. The SDK's own `timeout` (60 s
     * default) stays untouched — on the streaming path it does not bound a
     * body that keeps trickling, which is exactly the gap this closes.
     */
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        return parent::client($provider, $timeout)
            ->withOptions(['read_timeout' => max(1, (int) config('agents.limits.llm_idle_seconds', 120))]);
    }

    /**
     * Merge the config-declared `reasoning` block onto the Responses API body,
     * on top of everything the parent already assembled (tools, schema,
     * encrypted-content include for stateless reasoning turns, etc.).
     *
     * @param  array<string, mixed>  $body
     * @param  array<int, mixed>  $tools
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    protected function mergeSharedResponsesRequestOptions(
        array $body,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        Provider $provider,
    ): array {
        $body = parent::mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);

        $reasoning = $provider->additionalConfiguration()['reasoning'] ?? null;
        if (is_array($reasoning) && $reasoning !== [] && $this->isReasoningModel((string) ($body['model'] ?? ''))) {
            $body['reasoning'] = array_merge(
                is_array($body['reasoning'] ?? null) ? $body['reasoning'] : [],
                $reasoning,
            );
        }

        return $body;
    }

    /**
     * The 4-tier context guard (ENG-699 / ADR-0024 §10), applied to the growing
     * $messages the step loop hands each step BEFORE the request is built — so
     * we act on the about-to-be-sent body, not after a doomed request returns.
     * gpt-5.x/DeepSeek never get Anthropic's server-side context_management, so
     * this is the app-side equivalent. Tokens are ESTIMATED (chars/4, the same
     * heuristic ConversationMemory uses) — proactive beats one-step-late exact.
     *
     * - Tier 2 (Clear) at context_max_tokens: shed the OLDEST tool-result
     *   CONTENTS to a bare placeholder, keeping the pairing and the most-recent
     *   {@see KEEP_RECENT_TOOL_RESULTS}, until the next step fits. Never touches
     *   conversation history or the system prompt.
     * - Tier 3 (Fail): if even the recent-only body can't fit, throw a clean,
     *   retryable {@see TurnLimitExceededException} rather than let the provider
     *   reject the request opaquely.
     * - Tier 1 (Steer) at context_warn_tokens is layered on in {@see steerIfNearBudget}.
     *
     * A tier is disabled by a `0` threshold. Returns the (possibly leaner)
     * message list to send.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    public function guardStepContextBudget(array $messages, string $invocationId, ?string $instructions = null): array
    {
        $max = (int) config('agents.limits.context_max_tokens');

        if ($max > 0 && $this->estimateTokens($messages, $instructions) >= $max) {
            $messages = $this->clearOldestToolResults($messages, $instructions, $max);

            // Tier 3 — with only the recent-N tool results kept, a single step
            // still overflows: fail visibly rather than hand the provider a body
            // it will reject. Structurally near-impossible given lean-at-source.
            if ($this->estimateTokens($messages, $instructions) >= $max) {
                throw new TurnLimitExceededException(
                    'This turn outgrew the model’s context window even after older tool '
                    .'results were cleared — nothing was delivered; ask again to continue.',
                );
            }
        }

        return $this->steerIfNearBudget($messages, $invocationId, $instructions);
    }

    /**
     * Tier 1: when the (possibly already-cleared) body is at/over
     * context_warn_tokens, append the steer nudge — but only ONCE per turn, so
     * a long multi-step turn isn't scolded on every step. Keyed on the turn's
     * stable invocation id.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    private function steerIfNearBudget(array $messages, string $invocationId, ?string $instructions): array
    {
        $warn = (int) config('agents.limits.context_warn_tokens');

        if ($warn > 0
            && $this->steeredInvocationId !== $invocationId
            && $this->estimateTokens($messages, $instructions) >= $warn) {
            $this->steeredInvocationId = $invocationId;
            $messages[] = new UserMessage(self::STEER_MESSAGE);
        }

        return $messages;
    }

    /**
     * Tier 2: replace the CONTENTS of the oldest tool-result messages with a
     * bare placeholder (message kept, so tool_call/tool_result pairing and
     * ordering survive), clearing oldest-first until the estimate drops under
     * the ceiling — but never the most-recent {@see KEEP_RECENT_TOOL_RESULTS}.
     *
     * @param  Message[]  $messages
     * @return Message[]
     */
    private function clearOldestToolResults(array $messages, ?string $instructions, int $max): array
    {
        $toolResultIndexes = [];
        foreach ($messages as $i => $message) {
            if ($message instanceof ToolResultMessage) {
                $toolResultIndexes[] = $i;
            }
        }

        // Oldest-first, excluding the recent-N tail we always keep intact.
        $clearable = array_slice($toolResultIndexes, 0, max(0, count($toolResultIndexes) - self::KEEP_RECENT_TOOL_RESULTS));

        foreach ($clearable as $i) {
            if ($this->estimateTokens($messages, $instructions) < $max) {
                break;
            }
            $message = $messages[$i];
            if ($message instanceof ToolResultMessage) {
                $messages[$i] = $this->clearedToolResultMessage($message);
            }
        }

        return $messages;
    }

    /**
     * A copy of the tool-result message with each result's payload replaced by a
     * bare placeholder — id/name/arguments/call-id preserved so the provider
     * still sees a well-formed function_call_output. No retrieval id: reading a
     * cleared result back by id is a separate tier (ENG-695).
     */
    private function clearedToolResultMessage(ToolResultMessage $message): ToolResultMessage
    {
        return new ToolResultMessage($message->toolResults->map(fn (ToolResult $result): ToolResult => new ToolResult(
            id: $result->id,
            name: $result->name,
            arguments: $result->arguments,
            result: sprintf('[earlier %s result cleared to free context]', $result->name),
            resultId: $result->resultId,
        )));
    }

    /**
     * Estimate the token cost of the about-to-be-sent body: the chars/4
     * heuristic {@see \App\Services\Agent\ConversationMemory} already uses,
     * summed over the system prompt and every message's user/assistant text,
     * tool-call arguments, and tool-result output.
     *
     * @param  Message[]  $messages
     */
    private function estimateTokens(array $messages, ?string $instructions): int
    {
        $chars = strlen((string) $instructions);

        foreach ($messages as $message) {
            $chars += strlen((string) $message->content);

            if ($message instanceof \Laravel\Ai\Messages\AssistantMessage) {
                foreach ($message->toolCalls as $toolCall) {
                    $chars += strlen($toolCall->name)
                        + strlen((string) json_encode($toolCall->arguments ?: (object) []));
                }
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    $chars += strlen(is_string($toolResult->result)
                        ? $toolResult->result
                        : (string) json_encode($toolResult->result));
                }
            }
        }

        return intdiv($chars, 4);
    }

    /**
     * Raw-response capture (2026-07-15 diagnosis, debug-flag gated via the
     * `raw_capture` provider-config marker set by {@see \App\Services\AgentRuntime\LlmProviderFactory}).
     *
     * When on, buffer each generation's raw Responses-API SSE and log its tail
     * before handing it to the normal parser UNCHANGED — the only way to see WHY
     * a terminating `function_call` fails to assemble into a tool call (the SDK
     * finalizes a call only on `function_call_arguments.done`, but derives
     * `finish_reason` from the completed response's output items; a `function_call`
     * present without a processed `arguments.done` yields `finish=tool_calls` with
     * ZERO tool calls, dead-ending the loop). No-op (delegates to the parent) when
     * the marker is absent, so normal traffic streams live as before.
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        // 4-tier context guard (ENG-699): steer / clear / fail on the growing
        // message array BEFORE the body is built, so both the delegated and the
        // raw-capture paths send the guarded messages. Throws TurnLimitExceeded
        // (Tier 3) only when a single step can't fit even recent-tool-results-only.
        $messages = $this->guardStepContextBudget($messages, $invocationId, $instructions);

        // Absent the raw-capture marker, delegate to the parent unchanged. The
        // `instanceof` is a real runtime guard (only the concrete Provider carries
        // additionalConfiguration, and the vendor step methods expect it) AND the
        // thing that narrows $provider for the buildStepBody/client/processTextStream
        // calls below — which is why it sits in this condition rather than in a
        // bool: assigning it away narrows nothing.
        if (! $provider instanceof Provider
            || ! ($provider->additionalConfiguration()['raw_capture'] ?? false)) {
            return yield from parent::generateStreamStep(
                $invocationId, $provider, $model, $instructions, $messages,
                $tools, $schema, $options, $timeout, $stepContext,
            );
        }

        $body = $this->buildStepBody($provider, $model, $instructions, $messages, $tools, $schema, $options, $stepContext);
        $body['stream'] = true;

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)->withOptions(['stream' => true])->post('responses', $body),
        );

        $raw = (string) $response->toPsrResponse()->getBody();

        // Pull the failure fields out of the raw response (2026-07-15): a
        // terminating generation coming back `status:"failed"`/`"incomplete"` is
        // the dead-end trigger, and its `error` / `incomplete_details` explain WHY
        // Azure rejected it — but they sit near the top of a huge response object,
        // beyond any fixed tail. Extract them explicitly so the reason is legible.
        $failure = null;
        if (preg_match('/"status":"(failed|incomplete)"/', $raw, $sm)) {
            $failure = ['status' => $sm[1]];
            if (preg_match('/"error":(null|\{[^{}]*\})/', $raw, $em)) {
                $failure['error'] = mb_substr($em[1], 0, 600);
            }
            if (preg_match('/"incomplete_details":(null|\{[^{}]*\})/', $raw, $im)) {
                $failure['incomplete_details'] = mb_substr($im[1], 0, 400);
            }
        }

        Log::warning('OpenAiReasoningGateway — raw responses SSE (debug capture).', [
            'invocation_id' => $invocationId,
            'model' => $model,
            'bytes' => strlen($raw),
            // The extracted provider-failure fields (null on a healthy generation).
            'failure' => $failure,
            // Tail holds the terminating output items + response.completed — where
            // a non-assembling function_call shows (added/args.delta but no args.done).
            'tail' => substr($raw, -3500),
        ]);

        return yield from $this->processTextStream($invocationId, $provider, $model, Utils::streamFor($raw));
    }

    /**
     * Delegate to the SDK's stream loop, bracketing it so the seat's finish
     * reason can be repaired (ENG-941) from the item events the loop has
     * already walked past.
     *
     * The recorded item is cleared on the way IN as well as OUT: the way out is
     * skipped if the consumer abandons the generator mid-stream, and a stale
     * item must never be able to answer for a later response.
     *
     * @param  \Psr\Http\Message\StreamInterface  $streamBody
     * @return Generator<int, \Laravel\Ai\Streaming\Events\StreamEvent, mixed, \Laravel\Ai\Gateway\StepResponse|null>
     */
    protected function processTextStream(
        string $invocationId,
        Provider $provider,
        string $model,
        $streamBody,
    ): Generator {
        $this->lastFinishedOutputItem = null;

        $step = yield from parent::processTextStream($invocationId, $provider, $model, $streamBody);

        $this->lastFinishedOutputItem = null;

        return $step;
    }

    /**
     * Tee the decoded SSE events on their way through the parser, remembering
     * the last output item the stream FINISHED. Non-buffering by construction —
     * each event is observed and immediately yielded on, so the byte-by-byte
     * incremental read the parser does is untouched.
     *
     * @param  \Psr\Http\Message\StreamInterface  $streamBody
     * @return Generator<int, array<string, mixed>>
     */
    protected function parseServerSentEvents($streamBody): Generator
    {
        foreach (parent::parseServerSentEvents($streamBody) as $event) {
            if (($event['type'] ?? '') === 'response.output_item.done' && is_array($event['item'] ?? null)) {
                $this->lastFinishedOutputItem = $event['item'];
            }

            yield $event;
        }
    }

    /**
     * Repair the finish reason when the terminal `response.completed` arrives
     * with an EMPTY `output` array — the ChatGPT/Codex seat's shape (ENG-941).
     *
     * Measured live 2026-08-02, same prompt on both routes:
     *
     * - `gpt-5.5` (Azure) — `response.completed` carries `output` in full, so
     *   the SDK reads the last item and maps `message` → `stop`,
     *   `function_call` → `tool_calls`.
     * - `gpt-5.4-seat` — `status: "completed"` but `output: []`, on every call,
     *   with or without tools. The SDK's mapping keys off the last output
     *   item's `type`, so with nothing to read it returns `unknown`.
     *
     * The information is not lost by the route, only by the aggregate: the
     * stream's own `response.output_item.done` event carries the item verbatim
     * (`type` + `status`), which {@see parseServerSentEvents} records. So the
     * repair is to hand the parent's own mapping the item the seat omitted —
     * never a second mapping table, and never a guessed value.
     *
     * Why this matters beyond the log line: `AgentTurnRunner`'s dead-end guard
     * fires only on `tool_calls`, so an `unknown` finish reason silently
     * retires it for every agent opted onto the seat — a guard that reads as
     * wired, disabled by a config change. `AgentTurnRunnerSeatFinishReasonTest`
     * pins that end of it.
     *
     * Deliberately narrow — it repairs ONLY the case it measured:
     * - the parent must have produced `unknown` (a real reason is never overridden),
     * - the response must say `completed` (a `failed`/`incomplete` status already
     *   maps correctly through the empty aggregate, and any other status is not
     *   something we get to reinterpret),
     * - `output` must be empty (an output the parent could not map is a genuine
     *   unknown, not a missing aggregate),
     * - and an item must actually have finished. Absent one, `unknown` stands.
     *
     * @param  array<string, mixed>  $data
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        $reason = parent::extractFinishReason($data);

        if ($reason !== FinishReason::Unknown
            || ($data['status'] ?? '') !== 'completed'
            || ($data['output'] ?? []) !== []
            || $this->lastFinishedOutputItem === null) {
            return $reason;
        }

        $data['output'] = [$this->lastFinishedOutputItem];

        return parent::extractFinishReason($data);
    }
}
