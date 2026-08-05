<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\LiteLlmKeyException;
use App\Observability\Alerting\UpstreamIdentity;
use App\Services\LiteLlmKeyService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Mints a throwaway LiteLLM virtual key, hits /v1/chat/completions for each
 * supported model with a tiny "ping" request, and tears the key down. Exit 0
 * if every model responds with non-empty content; non-zero otherwise.
 *
 * Designed for CI smoke lanes and on-call manual checks. Always cleans up
 * its own key in a `finally` block.
 *
 * ## 🔑 Why `--max-tokens` defaults high (ENG-942)
 *
 * On a reasoning model the cap covers **reasoning plus output**, and the reasoning
 * comes first. The old default of 32 made `gemini-3.1-pro-preview` spend all 29
 * tokens thinking and return `content: null` with `finish_reason: length` — which
 * this command reported as "empty content", i.e. **a false FAILURE on a model that
 * works perfectly.** Measured 2026-08-01: the same prompt needs 120–202 completion
 * tokens to produce the word "pong", so the default is 512.
 *
 * That is the exact mirror of the false PASS this command carried for the seat
 * (see {@see pingSeatModel}). Both came from one cause — a ping calibrated without
 * regard to how the model under test actually answers — and a smoke test that is
 * wrong in either direction is worse than none, because it is read as coverage.
 * Raising the cap is nearly free: a few hundred tokens per model per run.
 */
final class LiteLlmSmoke extends Command
{
    protected $signature = 'litellm:smoke
                            {--max-tokens=512 : Tokens to ask each model to emit (must cover REASONING, see handle())}
                            {--include-image : Also generate one real image per image model (~$0.04 each)}
                            {--seat-advisory : Report a spilled seat reply as a warning instead of a failure (for deploy gates)}';

    protected $description = 'Mint a throwaway LiteLLM key, ping each supported model, tear the key down.';

    public function handle(LiteLlmKeyService $keys): int
    {
        $masterKey = (string) config('services.litellm.master_key');
        if ($masterKey === '') {
            $this->error('LITELLM_MASTER_KEY is not configured.');

            return self::FAILURE;
        }

        $alias = 'ci-smoke-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(2));
        $employee = $this->stubEmployee($alias);

        $this->line("Minting throwaway key alias={$alias}…");
        try {
            $minted = $keys->mint($employee);
        } catch (LiteLlmKeyException $e) {
            $this->error("Mint failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $key = $minted['key'];
        $models = (array) config('services.litellm.default_models');
        $maxTokens = (int) $this->option('max-tokens');

        $allOk = $this->assertBudgetApplied($minted['raw']);

        $imageModels = (array) config('services.litellm.image_models', []);

        try {
            foreach ($models as $model) {
                if ($model === SeatOptIn::SEAT_PROXY_MODEL) {
                    $allOk = $this->pingSeatModel($key) && $allOk;

                    continue;
                }

                if (in_array($model, $imageModels, true)) {
                    // Image models 4xx on /chat/completions. A real ping costs
                    // ~$0.04/image, so it's opt-in.
                    if ($this->option('include-image')) {
                        $allOk = $this->pingImageModel($key, $model) && $allOk;
                    } else {
                        $this->line("→ {$model} (image model — skipped; use --include-image to ping)");
                    }

                    continue;
                }

                $allOk = $this->pingModel($key, $model, $maxTokens) && $allOk;
            }
        } finally {
            try {
                $keys->delete($key);
                $this->line('Tore down key.');
            } catch (LiteLlmKeyException $e) {
                $this->warn("Cleanup failed (HTTP {$e->httpStatus}): {$e->getMessage()}");
            }
        }

        return $allOk ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Verify the mint response carries an enforced budget cap. LiteLLM only
     * gates requests on the top-level `max_budget` + `budget_duration` fields;
     * if those are null on a freshly-minted key, the proxy is silently
     * dropping the budget config and the key has no spend ceiling.
     *
     * @param  array<string, mixed>  $raw
     */
    private function assertBudgetApplied(array $raw): bool
    {
        $maxBudget = $raw['max_budget'] ?? null;
        $duration = $raw['budget_duration'] ?? null;

        if ($maxBudget === null || $duration === null) {
            $this->error("Budget not applied — max_budget={$this->fmt($maxBudget)} budget_duration={$this->fmt($duration)}");

            return false;
        }

        $this->info("  budget ok (max=\${$maxBudget}/{$duration})");

        return true;
    }

    private function fmt(mixed $value): string
    {
        return $value === null ? 'null' : (string) $value;
    }

    private function pingModel(string $key, string $model, int $maxTokens): bool
    {
        $baseUrl = rtrim((string) config('services.litellm.base_url'), '/').'/v1';
        $this->line("→ {$model}");

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($key)
                ->acceptJson()
                ->asJson()
                ->timeout(60)
                ->post('/chat/completions', [
                    'model' => $model,
                    'max_tokens' => $maxTokens,
                    'messages' => [
                        ['role' => 'user', 'content' => 'ping — reply with the single word "pong".'],
                    ],
                ]);
        } catch (ConnectionException $e) {
            $this->error("  unreachable: {$e->getMessage()}");

            return false;
        }

        if (! $response->successful()) {
            $this->error('  HTTP '.$response->status().': '.$this->truncate($response->body()));

            return false;
        }

        $content = (string) ($response->json('choices.0.message.content') ?? '');
        if ($content === '') {
            // Name the cause rather than the symptom. A reasoning model that burned
            // the whole cap thinking reports `finish_reason: length` with null
            // content, which is a mis-sized PING — not a broken model — and reads
            // identically to a mute upstream unless the message says so.
            if ((string) $response->json('choices.0.finish_reason') === 'length') {
                $used = $response->json('usage.completion_tokens');
                $this->error(sprintf(
                    '  empty content, cut off at the token cap (finish_reason=length, completion_tokens=%s, --max-tokens=%d). '
                    .'On a reasoning model the cap covers reasoning too — raise --max-tokens; this is the ping, not the model.',
                    $used === null ? '?' : (string) $used,
                    $maxTokens,
                ));

                return false;
            }

            $this->error('  empty content (raw: '.$this->truncate($response->body()).')');

            return false;
        }

        $this->info('  ok ('.strlen($content).' chars)');

        return true;
    }

    /**
     * The flat-rate ChatGPT/Codex seat, which needs its own ping for two reasons
     * that {@see pingModel} gets wrong — both measured live on 2026-07-31 (ENG-889).
     *
     * ## 1. The ordinary ping's call shape is BROKEN on this route
     *
     * `pingModel()` sends a buffered (non-streaming) `/chat/completions`. On
     * `chatgpt/*` that raises `Unknown items in responses API response: []`
     * upstream — which is exactly why {@see \App\Services\LlmProxyService} was
     * changed to stream unconditionally (ENG-933). So this ping streams, because a
     * smoke test that uses a shape the app does not use is testing nothing the app
     * depends on.
     *
     * ## 2. 🔑 A green result meant NOTHING, because the fallback rescues it
     *
     * The proxy declares `gpt-5.4-seat → gpt-5.4` (ENG-884), and that fallback is a
     * bare `except Exception`. So the buffered call above **still returns HTTP 200
     * with the word "pong"** — served by *metered Azure*, carrying
     * `x-litellm-attempted-fallbacks: 1`. `pingModel()` would have reported the seat
     * healthy while the seat served not one byte.
     *
     * That is the absorber-blinds-the-signal trap arriving inside the very tool
     * meant to verify the seat: **the thing that keeps the platform up is the thing
     * that hides the seat being dead.** Hence the assertion here is not "did a reply
     * arrive" but "did the reply come from the SEAT" — read from
     * `x-litellm-attempted-fallbacks` plus the api_base marker owned by
     * {@see UpstreamIdentity}, so this and the spill readers cannot drift.
     *
     * This deliberately does NOT route through `LlmProxyService`: that class exists
     * to abstract the transport away, and the transport headers are the whole
     * assertion. It is also, in effect, the deploy-time "is the seat present and
     * entitled" check ENG-889 step 9 asked for — `ignore_invalid_deployments=True`
     * means a dropped seat deployment still reports `/health/readiness` 200.
     */
    private function pingSeatModel(string $key): bool
    {
        $model = SeatOptIn::SEAT_PROXY_MODEL;
        $baseUrl = rtrim((string) config('services.litellm.base_url'), '/').'/v1';
        $this->line("→ {$model} (seat — streamed, asserts the SEAT answered)");

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($key)
                ->asJson()
                ->timeout(120)
                ->post('/chat/completions', [
                    'model' => $model,
                    'stream' => true,
                    'messages' => [
                        ['role' => 'user', 'content' => 'ping — reply with the single word "pong".'],
                    ],
                ]);
        } catch (ConnectionException $e) {
            $this->error("  unreachable: {$e->getMessage()}");

            return false;
        }

        if (! $response->successful()) {
            $this->error('  HTTP '.$response->status().': '.$this->truncate($response->body()));

            return false;
        }

        // Minimal SSE read: enough to prove content came back. The decode that
        // production actually relies on is LlmProxyService::decodeReply(), covered
        // by its own tests; duplicating it here would be a second reader of one
        // format, which is the drift this repo keeps paying for.
        $content = '';
        foreach (explode("\n", $response->body()) as $line) {
            if (! str_starts_with($line, 'data: ')) {
                continue;
            }
            $payload = trim(substr($line, 6));
            if ($payload === '' || $payload === '[DONE]') {
                continue;
            }
            $chunk = json_decode($payload, true);
            if (is_array($chunk)) {
                $content .= (string) data_get($chunk, 'choices.0.delta.content', '');
            }
        }

        if (trim($content) === '') {
            $this->error('  empty content across the whole stream (raw: '.$this->truncate($response->body()).')');

            return false;
        }

        $apiBase = (string) $response->header('x-litellm-model-api-base');
        $fallbacks = (int) $response->header('x-litellm-attempted-fallbacks');
        $marker = UpstreamIdentity::apiBaseMarkerFor('chatgpt');

        if ($fallbacks > 0 || ($marker !== null && ! str_contains(strtolower($apiBase), $marker))) {
            $this->error("  SPILLED — the reply came from '{$apiBase}' after {$fallbacks} fallback(s), not from the seat.");
            $this->warn('  The platform is FINE (that is what the fallback is for) but the seat is earning nothing.');

            // 🔑 A spill does NOT discriminate a throttled seat from a dropped
            // deployment — both arrive as an Azure fallback with a 200 (ENG-942).
            // On a deploy gate that ambiguity is decisive in one direction: hitting
            // the 5-hour message allowance is the seat working as designed, and
            // blocking every deploy until the window resets would be an outage we
            // inflicted on ourselves over a healthy condition. So the deploy passes
            // --seat-advisory and this degrades to a warning, while the FLAGLESS
            // default stays strict for on-call use, which is what ENG-889 built.
            //
            // Nothing is lost by warning: the spill readers (ENG-895/925) carry this
            // exact condition to the daily digest, keyed on the same UpstreamIdentity
            // marker read above. This is the one place where "something else already
            // observes it" is a true statement rather than an assumption.
            if ($this->option('seat-advisory')) {
                $this->warn('  --seat-advisory: not failing the run. The daily upstream_spill digest owns this condition.');

                return true;
            }

            return false;
        }

        $this->info("  ok — served by the seat ({$apiBase}), 0 fallbacks, ".strlen($content).' chars');

        return true;
    }

    /**
     * One real image generation (~$0.04). Verifies the fal_ai route end to
     * end under a freshly-minted virtual key: allow-list, provider key on the
     * proxy, and the OpenAI images response shape.
     */
    private function pingImageModel(string $key, string $model): bool
    {
        $baseUrl = rtrim((string) config('services.litellm.base_url'), '/').'/v1';
        $this->line("→ {$model} (image, ~\$0.04)");

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($key)
                ->acceptJson()
                ->asJson()
                ->timeout(120)
                ->post('/images/generations', [
                    'model' => $model,
                    'prompt' => 'a red apple on a white table',
                    'n' => 1,
                ]);
        } catch (ConnectionException $e) {
            $this->error("  unreachable: {$e->getMessage()}");

            return false;
        }

        if (! $response->successful()) {
            $this->error('  HTTP '.$response->status().': '.$this->truncate($response->body()));

            return false;
        }

        $url = $response->json('data.0.url');
        $b64 = $response->json('data.0.b64_json');
        if (! is_string($url) && ! is_string($b64)) {
            $this->error('  no image in response (raw: '.$this->truncate($response->body()).')');

            return false;
        }

        $this->info('  ok ('.(is_string($url) ? $url : 'b64_json, '.strlen($b64).' chars').')');

        return true;
    }

    private function truncate(string $body): string
    {
        return mb_strlen($body) > 200 ? mb_substr($body, 0, 200).'…' : $body;
    }

    /**
     * Build a non-persisted AiEmployee that only exists to give
     * LiteLlmKeyService::mint() the metadata fields it needs (key alias,
     * tags). Never saved.
     */
    private function stubEmployee(string $alias): \App\Models\AiEmployee
    {
        $stub = new \App\Models\AiEmployee;
        $stub->id = $alias;
        $stub->user_id = 'smoke';

        return $stub;
    }
}
