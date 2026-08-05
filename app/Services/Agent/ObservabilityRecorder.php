<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\AgentLlmCall;
use App\Models\AgentToolRun;
use App\Models\AiEmployee;
use App\Models\ChatMessage;
use App\Services\Billing\TurnUsage;
use Illuminate\Support\Str;

/**
 * Writes the LLM-call and tool-run debugging detail into prunable side-tables
 * (ENG-620, ADR-0024 §29/§35/§43). Full prompts/responses/payloads are kept
 * only when the turn is sampled (1-in-N via `agents.observability`) or the
 * agent's debug flag is on; otherwise a hash + a truncated summary + the cheap
 * token/latency metrics. It NEVER writes chat history — chat_messages/blocks
 * are the durable transcript and are owned elsewhere.
 *
 * Best-effort by contract: every public method swallows its own failures so an
 * observability write can never break a live turn.
 */
final class ObservabilityRecorder
{
    /** run_id => resolved assistant chat_message_id (memoised per turn). */
    private array $messageIdCache = [];

    public function recordLlmCall(
        AiEmployee $employee,
        ?string $runId,
        string $model,
        TurnUsage $usage,
        int $latencyMs,
        string $system,
        string $responseText,
        ?string $finishReason = null,
    ): void {
        try {
            // Force full fidelity when the turn ended with NO answer text: an
            // empty final message is the exact anomaly we need the whole picture
            // for (2026-07-15 first-plan incident), and the 10% sample would
            // otherwise drop it 9 times out of 10. Empty turns are cheap to store
            // in full anyway.
            $full = $this->fullFidelity($employee) || trim($responseText) === '';

            AgentLlmCall::create([
                'ai_employee_id' => $employee->id,
                'chat_message_id' => $this->messageIdFor($runId),
                'run_id' => $runId,
                'model' => $model,
                'call_count' => $usage->callCount,
                // Always stored — a 32-char string that is the single best signal
                // for WHY a turn ended (stop / length / tool_calls / content_filter),
                // so it is never gated by fidelity sampling.
                'finish_reason' => $finishReason,
                'input_tokens' => $usage->totalInputTokens(),
                'output_tokens' => $usage->outputTokens,
                'cache_read_tokens' => $usage->cacheReadTokens,
                'cache_write_tokens' => $usage->cacheWriteTokens,
                'reasoning_tokens' => $usage->reasoningTokens,
                'latency_ms' => max(0, $latencyMs),
                'system_prompt_hash' => hash('sha256', $system),
                'fidelity' => $full ? 'full' : 'summary',
                'request_messages' => $full ? ['system' => $system] : null,
                'response_summary' => $this->summarize($responseText),
                'response_body' => $full ? $responseText : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function recordToolRun(
        AiEmployee $employee,
        ?string $runId,
        string $blockId,
        string $toolName,
        string $status,
        array $args,
        mixed $result,
        int $latencyMs,
    ): void {
        try {
            $full = $this->fullFidelity($employee);

            AgentToolRun::create([
                'ai_employee_id' => $employee->id,
                'chat_message_id' => $this->messageIdFor($runId),
                'run_id' => $runId,
                'block_id' => $blockId,
                'tool_name' => $toolName,
                'status' => $status,
                'latency_ms' => max(0, $latencyMs),
                // Args are cheap and the whole point of the detail table, so keep
                // them always. The (potentially large) raw result is full-only.
                'args' => $args,
                'result' => $full ? $result : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Full fidelity when the agent's debug flag is on, or the turn falls in the
     * configured sample. Rate >= 1.0 always samples, <= 0.0 never.
     */
    private function fullFidelity(AiEmployee $employee): bool
    {
        if ($employee->hasObservabilityDebug()) {
            return true;
        }

        $rate = (float) config('agents.observability.detail_sample_rate', 0.1);
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }

        return random_int(1, (int) round(1 / $rate)) === 1;
    }

    private function summarize(string $text): string
    {
        $limit = (int) config('agents.observability.response_summary_chars', 2000);

        return Str::limit($text, max(1, $limit), '…');
    }

    private function messageIdFor(?string $runId): ?int
    {
        if ($runId === null || $runId === '') {
            return null;
        }
        if (array_key_exists($runId, $this->messageIdCache)) {
            return $this->messageIdCache[$runId];
        }

        $id = ChatMessage::query()
            ->where('gateway_run_id', $runId)
            ->where('role', 'assistant')
            ->orderByDesc('id')
            ->value('id');

        return $this->messageIdCache[$runId] = ($id !== null ? (int) $id : null);
    }
}
