<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

use App\Exceptions\LlmKeyBlockedException;
use App\Exceptions\LlmKeyMissingException;
use App\Exceptions\LlmRateLimitedException;
use App\Models\AiEmployee;
use Illuminate\Http\Client\RequestException;

/**
 * The single place SDK↔LiteLLM wiring is built (ADR-0024 §24). For the
 * laravel cohort the DB is the sole config source — ai_employees.litellm_key
 * (virtual key), .model, and config JSON (thinking/reasoning) replace the
 * GCP instance-metadata channel that retires with the VMs.
 *
 * Slice-0 findings encoded here (docs/design/slice0-sdk-spike.md):
 * - driver `deepseek`, NOT `openai-compatible`: same chat-completions
 *   dialect, but only the DeepSeek gateway parses `delta.reasoning_content`
 *   (thinking deltas — frozen event vocab needs them).
 * - AiManager caches provider instances by NAME, so the name embeds a hash
 *   of the key: a rotated key resolves a fresh provider, never the stale one.
 * - No cache_control writer exists in laravel/ai v0.9 — Anthropic explicit
 *   caching is off the table for v1; proxy-side automatic caching still
 *   applies on OpenAI-family routes.
 */
final class LlmProviderFactory
{
    /**
     * Register (idempotently) and return the employee's provider name.
     *
     * @throws LlmKeyMissingException
     */
    public function providerFor(AiEmployee $employee): string
    {
        $key = (string) ($employee->litellm_key ?? '');
        if ($key === '') {
            throw LlmKeyMissingException::for($employee->id);
        }

        $model = $this->modelFor($employee);

        // Driver selection is per model family (ADR-0024 §22/§24). OpenAI
        // reasoning models (gpt-5.x, o-series) go through the Responses API so
        // their reasoning SUMMARY streams as thinking — chat-completions only
        // returns a reasoning token count for them. Everyone else keeps the
        // `deepseek` chat-completions driver, which surfaces reasoning_content
        // natively for models that emit it (e.g. qwen).
        $reasoning = $this->reasoningConfigFor($employee, $model);
        $driver = self::isOpenAiReasoningModel($model) ? 'openai-reasoning' : 'deepseek';

        $config = [
            'driver' => $driver,
            'url' => rtrim((string) config('services.litellm.base_url'), '/').'/v1',
            'key' => $key,
            'models' => ['text' => ['default' => $model]],
        ];
        // Raw-response capture (2026-07-15 diagnosis): when the agent's debug flag
        // is on, thread a marker into the provider config so OpenAiReasoningGateway
        // tees each generation's raw Responses-API SSE to the log — the only way to
        // see WHY a terminating `function_call` doesn't assemble (empty toolCalls
        // on a `tool_calls` finish). Off by default; costs nothing when unset.
        $rawCapture = $employee->hasObservabilityDebug();
        if ($driver === 'openai-reasoning') {
            // Stateless: we own the history window, so no server-side threading;
            // this also triggers the SDK's `reasoning.encrypted_content` include
            // so reasoning survives across tool steps within the turn.
            $config['store'] = false;
            if ($reasoning !== []) {
                $config['reasoning'] = $reasoning;
            }
            if ($rawCapture) {
                $config['raw_capture'] = true;
            }
        }

        // The name embeds the config signature (key + model + driver + reasoning +
        // raw-capture) so a long-lived worker never reuses a provider instance
        // cached under a stale model/driver/reasoning/capture setting.
        $name = sprintf(
            'litellm-emp-%s-%s',
            $employee->id,
            substr(hash('sha256', $key.'|'.$model.'|'.$driver.'|'.json_encode($reasoning).'|'.($rawCapture ? 'raw' : '')), 0, 12),
        );

        if (config("ai.providers.{$name}") === null) {
            config(["ai.providers.{$name}" => $config]);
        }

        return $name;
    }

    /** OpenAI-family reasoning models: reasoning summary lives on the Responses API only. */
    public static function isOpenAiReasoningModel(string $model): bool
    {
        return (str_starts_with($model, 'gpt-5') && ! str_starts_with($model, 'gpt-5-chat'))
            || str_starts_with($model, 'o1')
            || str_starts_with($model, 'o3')
            || str_starts_with($model, 'o4-mini');
    }

    /**
     * The `reasoning` block for the Responses API, from the employee's thinking
     * effort (config.model_thinking) and reasoning visibility. `summary: auto`
     * is what makes the reasoning stream as thinking — requested only when the
     * employee has reasoning visible (default). `effort` still rides along when
     * hidden so the model reasons at the configured depth without narrating.
     *
     * @return array<string, mixed>
     */
    private function reasoningConfigFor(AiEmployee $employee, string $model): array
    {
        if (! self::isOpenAiReasoningModel($model)) {
            return [];
        }

        $level = $employee->modelThinking()['litellm/'.$model] ?? AiEmployee::DEFAULT_THINKING_LEVEL;
        // gpt-5.x is a reasoning model — there is no "off"; the lightest setting
        // is minimal effort.
        $reasoning = ['effort' => $level === 'none' ? 'minimal' : $level];

        if ($employee->reasoningVisibility() === 'streamed') {
            $reasoning['summary'] = 'auto';
        }

        return $reasoning;
    }

    /**
     * The employee's chat model, bare (LiteLLM route id). Fallback chain:
     * employee row → platform default (ai.providers.litellm models config).
     */
    public function modelFor(AiEmployee $employee): string
    {
        $stored = (string) ($employee->model ?? '');
        $bare = str_contains($stored, '/')
            ? substr($stored, (int) strrpos($stored, '/') + 1)
            : $stored;

        return $bare !== ''
            ? $bare
            : (string) config('ai.providers.litellm.models.text.default', 'gpt-5.5');
    }

    /**
     * Map a LiteLLM transport failure to the typed taxonomy so turns fail
     * with a user-legible cause. Anything unrecognized passes through.
     */
    public function mapTransportError(\Throwable $e): \Throwable
    {
        // The SDK wraps 429s in its own exception before the transport error
        // surfaces; recognize both layers.
        if ($e instanceof \Laravel\Ai\Exceptions\RateLimitedException) {
            return new LlmRateLimitedException;
        }

        if (! $e instanceof RequestException) {
            return $e;
        }

        $status = $e->response->status();
        $body = strtolower((string) $e->response->body());

        if ($status === 401 && str_contains($body, 'blocked')) {
            return new LlmKeyBlockedException;
        }
        if ($status === 429) {
            return new LlmRateLimitedException;
        }

        return $e;
    }
}
