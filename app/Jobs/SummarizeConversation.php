<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ChatConversation;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Agent\ConversationMemory;
use App\Services\AgentRuntime\LlmProviderFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Streaming\Events\TextDelta;

use function Laravel\Ai\agent;

/**
 * Regenerates a conversation's rolling summary (ADR-0024 §10) after turns
 * were evicted from the window. Merges the previous summary with the newly
 * evicted turns, capped at ~2k tokens, using the employee's own model.
 * Failures log and leave the old summary — the next eviction re-dispatches.
 *
 * ## Why the call is STREAMED (ENG-943)
 *
 * This was the last caller in the app to use the SDK's BUFFERED `->prompt()`,
 * and on `chatgpt/*` (the flat-rate seat) that shape does not work at all: the
 * route answers with raw SSE where a JSON body is expected, `$response->json()`
 * is null, and `OpenAiGateway::validateTextResponse()` throws a `TypeError`.
 * Streaming is the shape every other caller already uses (`AgentTurnRunner`,
 * `RunSubtaskTool`) and it works on Azure and the seat alike, so there is one
 * path rather than a per-upstream branch. Same root cause ENG-933 fixed for
 * `LlmProxyService`; that fix did not generalise here because this is a
 * different class on a different SDK.
 *
 * ## Why `\Exception` and not `\Throwable` (ENG-943)
 *
 * The old `catch (\Throwable)` was written for "the model gave us a bad
 * summary" and silently absorbed "this code path cannot execute on this model"
 * as well — so a seat agent's `rolling_summary` never advanced while
 * `ConversationMemory` kept evicting turns, which is indistinguishable from a
 * forgetful model. `\Error` (a `TypeError` included) now propagates: it is not
 * transient, so `ReliabilityRetryGate` dead-letters the job immediately and
 * `Signal::JobFailedBestEffort` carries it to the operator digest. A model that
 * answered poorly still only warns and keeps the previous summary.
 */
final class SummarizeConversation implements HasLane, HasReliabilityProfile, ShouldQueue
{
    use Queueable, Reliable, RoutedByLane;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 120;

    public function __construct(public readonly int $conversationId)
    {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Bulk;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::BestEffort;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::Idempotent;
    }

    public function handle(): void
    {
        $conversation = ChatConversation::query()->find($this->conversationId);
        $employee = $conversation?->aiEmployee;
        if ($conversation === null || $employee === null) {
            return;
        }

        $memory = app(ConversationMemory::class);
        $window = $memory->window($conversation);
        $through = $window['evictedThroughId'];
        if ($through === null || ! $window['evicted']) {
            return;
        }

        // Everything the summary must now cover: previously summarized ground
        // (as the old summary) + turns between the old high-water mark and
        // the new window edge.
        $evicted = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->where('id', '>', (int) ($conversation->summarized_through_id ?? 0))
            ->where('id', '<=', $through)
            ->orderBy('id')
            ->get()
            ->map(fn ($m) => strtoupper((string) $m->role).': '.trim((string) $m->text))
            ->filter(fn (string $line): bool => ! str_ends_with($line, ':'))
            ->implode("\n");

        $previous = trim((string) ($conversation->rolling_summary ?? ''));
        $prompt = ($previous !== '' ? "PREVIOUS SUMMARY:\n{$previous}\n\n" : '')
            ."NEWLY ARCHIVED TURNS:\n{$evicted}\n\n"
            .'Merge into ONE running summary of the conversation so far. Keep decisions, facts, names, numbers and open threads. Max ~1500 words.';

        $factory = app(LlmProviderFactory::class);
        $model = $factory->modelFor($employee);

        try {
            $summary = $this->streamSummary($prompt, $factory->providerFor($employee), $model);
        } catch (\Exception $e) {
            Log::warning('SummarizeConversation — summary generation failed; keeping the old one.', [
                'conversation_id' => $this->conversationId,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if (trim($summary) === '') {
            // Was a bare `return` — an empty reply left no trace at all, which is
            // the same silence ENG-943 exists to remove. It stays a warning rather
            // than a throw: a model with nothing to say is a legitimate outcome,
            // unlike a call shape that cannot execute.
            Log::warning('SummarizeConversation — the model streamed no summary text; keeping the old one.', [
                'conversation_id' => $this->conversationId,
                'model' => $model,
            ]);

            return;
        }

        $conversation->forceFill([
            'rolling_summary' => mb_substr(trim($summary), 0, ConversationMemory::SUMMARY_MAX_CHARS),
            'summarized_through_id' => $through,
        ])->save();
    }

    /**
     * The summary as streamed text. Only `TextDelta` is collected — a reasoning
     * model on the Responses path also streams `ReasoningDelta`, which is the
     * model's thinking and must never reach the summary body.
     */
    private function streamSummary(string $prompt, string $provider, string $model): string
    {
        $summary = '';

        $stream = agent('You summarize conversations faithfully and compactly.')->stream(
            $prompt,
            provider: $provider,
            model: $model,
        );

        foreach ($stream as $event) {
            if ($event instanceof TextDelta) {
                $summary .= $event->delta;
            }
        }

        return $summary;
    }
}
