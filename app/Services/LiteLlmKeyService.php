<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\LiteLlmKeyException;
use App\Models\AiEmployee;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Admin-side client for the LiteLLM proxy at lite-llm.on-forge.com.
 *
 * The master key authenticates every call. It is read once from
 * `services.litellm.master_key` and never logged or echoed in exception
 * messages — the per-agent virtual keys we mint are the only LiteLLM
 * credentials that ever leave this server.
 *
 * Endpoint reference: docs/billing/LITELLM_KEY_PROVISIONING.md.
 */
final class LiteLlmKeyService
{
    /**
     * Mint a per-agent virtual key. Returns the response object verbatim
     * so callers can persist whatever subset of fields they need (we
     * currently store `key`, `key_alias`, plus a minted_at timestamp).
     *
     * @return array{key: string, key_alias: string, raw: array<string, mixed>}
     */
    public function mint(AiEmployee $employee): array
    {
        $alias = $this->aliasFor($employee);

        // No `tags` key — the lite-llm.on-forge.com proxy runs non-Enterprise
        // and rejects tags with HTTP 403. Per-key context lives in metadata
        // instead, which we already index from the spend UI.
        // Budget is set via top-level `max_budget` + `budget_duration` — those
        // are the fields LiteLLM's request gate actually checks. The earlier
        // `budget_limits` array form silently no-ops on non-Enterprise (stored
        // on the key object, never wired into the enforcement path), which is
        // why agent keys were minting without a cap.
        $payload = [
            'key_alias' => $alias,
            'models' => $this->allowedModels(),
            'rpm_limit' => (int) config('services.litellm.default_rpm'),
            'tpm_limit' => (int) config('services.litellm.default_tpm'),
            'max_parallel_requests' => (int) config('services.litellm.default_parallel'),
            'max_budget' => (float) config('services.litellm.default_daily_budget'),
            'budget_duration' => '1d',
            'metadata' => [
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'env' => app()->environment(),
            ],
        ];

        $response = $this->request('/key/generate', $payload);

        if (! $response->successful()) {
            throw LiteLlmKeyException::mintFailed($response->status(), $response->body());
        }

        $raw = (array) $response->json();
        $key = (string) ($raw['key'] ?? '');
        if ($key === '') {
            throw LiteLlmKeyException::mintFailed(
                $response->status(),
                'response missing `key` field',
            );
        }

        return [
            'key' => $key,
            'key_alias' => $alias,
            'raw' => $raw,
        ];
    }

    /**
     * Mint the ONE platform-level virtual key (ENG-891).
     *
     * Unlike {@see mint}, this key belongs to no employee: it pays for the LLM
     * calls made before any AiEmployee exists (onboarding's brand step, via
     * PlatformLlmClient) and for the public free-tool description generators
     * (ENG-892), which have no employee at all. Those two paths used to bypass
     * the proxy entirely, which is why they carried no spend attribution.
     *
     * Provisioning lives here rather than in a shell one-liner so the key's
     * scope and caps are reproducible and reviewable — `embedding_key`, the
     * other key of this kind, was minted by hand and left no record of what it
     * was granted.
     *
     * Deliberately scoped from `platform_models`, NOT `default_models`: both
     * ids this key needs were removed from the agent list by ENG-888, so
     * inheriting it would mint a key that 403s on every call it exists for.
     *
     * Run via `php artisan litellm:platform-key`. The returned key is shown
     * once and must be stored as LITELLM_PLATFORM_KEY — the proxy never
     * discloses it again.
     *
     * @return array{key: string, key_alias: string, raw: array<string, mixed>}
     */
    public function mintPlatformKey(): array
    {
        $alias = 'platform-llm';

        $payload = [
            'key_alias' => $alias,
            'models' => array_values((array) config('services.litellm.platform_models')),
            'rpm_limit' => (int) config('services.litellm.platform_rpm'),
            'tpm_limit' => (int) config('services.litellm.platform_tpm'),
            'max_parallel_requests' => (int) config('services.litellm.platform_parallel'),
            'max_budget' => (float) config('services.litellm.platform_daily_budget'),
            'budget_duration' => '1d',
            'metadata' => [
                'purpose' => 'platform LLM calls with no AiEmployee to bill',
                'env' => app()->environment(),
            ],
        ];

        $response = $this->request('/key/generate', $payload);

        if (! $response->successful()) {
            throw LiteLlmKeyException::mintFailed($response->status(), $response->body());
        }

        $raw = (array) $response->json();
        $key = (string) ($raw['key'] ?? '');
        if ($key === '') {
            throw LiteLlmKeyException::mintFailed($response->status(), 'response missing `key` field');
        }

        return [
            'key' => $key,
            'key_alias' => $alias,
            'raw' => $raw,
        ];
    }

    /**
     * Idempotent delete. 404 is success — the key is already gone.
     */
    public function delete(string $key): bool
    {
        $response = $this->request('/key/delete', ['keys' => [$key]]);

        if ($response->successful() || $response->status() === 404) {
            return true;
        }

        throw LiteLlmKeyException::deleteFailed($response->status(), $response->body());
    }

    /**
     * Re-stamp an existing key's metadata with its employee's CURRENT owner.
     *
     * {@see mint} bakes `user_id` into the key metadata, which is what the
     * spend UI groups by. That snapshot goes stale the moment an agent changes
     * hands, so `agent:transfer` calls this to keep proxy-side attribution
     * pointing at whoever actually pays now. Metadata only — caps, models and
     * the key material itself are untouched, so this is safe to re-run.
     */
    public function updateOwnerMetadata(AiEmployee $employee): void
    {
        $key = (string) $employee->litellm_key;
        if ($key === '') {
            return;
        }

        $response = $this->request('/key/update', [
            'key' => $key,
            'metadata' => [
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'env' => app()->environment(),
            ],
        ]);

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/update', $response->status(), $response->body());
        }
    }

    /**
     * Bring an existing key's model allowlist back in line with config.
     *
     * 🚨 **Why this has to exist.** {@see mint} sends `models` exactly once, at
     * `/key/generate`, so a key's allowlist is a SNAPSHOT of
     * `services.litellm.default_models` as it stood the day that agent was created.
     * Adding a model to that config therefore does nothing for any key already
     * minted — the proxy 403s the new id while the agent row cheerfully claims to
     * be on it. Silent, and it presents as a model fault rather than an access one,
     * which is the same disguise the ChatGPT seat's entitlement refusal wears
     * (ENG-919).
     *
     * That made "point an agent at `gpt-5.4-seat`" a TWO-operation change with an
     * invisible second half (ENG-938). Anything that changes an agent's model must
     * call this; both live callers do:
     * {@see \App\Console\Commands\SeatOptIn} and the admin update path.
     *
     * Idempotent and safe to re-run — it asserts config, it does not diff. Sends
     * only `models`, so caps, metadata and the key material are untouched.
     */
    public function syncModels(AiEmployee $employee): void
    {
        $key = (string) $employee->litellm_key;
        if ($key === '') {
            return;
        }

        $response = $this->request('/key/update', [
            'key' => $key,
            'models' => $this->allowedModels(),
        ]);

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/update', $response->status(), $response->body());
        }
    }

    /**
     * The model allowlist every key gets, minted or updated.
     *
     * One reader, shared by {@see mint} and {@see syncModels}, because those two
     * sending different lists is precisely the drift that makes an opted-in agent
     * 403 — and it would only show up on keys minted before whichever list is
     * shorter. `LiteLlmKeyServiceTest` pins that they agree.
     *
     * @return array<int, string>
     */
    private function allowedModels(): array
    {
        return array_values((array) config('services.litellm.default_models'));
    }

    public function block(string $key): void
    {
        $response = $this->request('/key/block', ['key' => $key]);

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/block', $response->status(), $response->body());
        }
    }

    public function unblock(string $key): void
    {
        $response = $this->request('/key/unblock', ['key' => $key]);

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/unblock', $response->status(), $response->body());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function regenerate(string $key): array
    {
        $response = $this->request('/key/regenerate', ['key' => $key, 'new_master_key' => false]);

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/regenerate', $response->status(), $response->body());
        }

        return (array) $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function info(string $key): array
    {
        try {
            $response = $this->client()->get('/key/info', ['key' => $key]);
        } catch (ConnectionException $e) {
            throw LiteLlmKeyException::unreachable('/key/info', $e);
        }

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed('/key/info', $response->status(), $response->body());
        }

        return (array) $response->json();
    }

    public function aliasFor(AiEmployee $employee): string
    {
        return 'agent-'.$employee->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function request(string $endpoint, array $payload): Response
    {
        try {
            return $this->client()->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            throw LiteLlmKeyException::unreachable($endpoint, $e);
        }
    }

    private function client(): PendingRequest
    {
        $masterKey = (string) config('services.litellm.master_key');
        if ($masterKey === '') {
            throw new LiteLlmKeyException(
                'LITELLM_MASTER_KEY is not configured. Cannot reach the proxy admin API.',
            );
        }

        return Http::baseUrl((string) config('services.litellm.base_url'))
            ->withToken($masterKey)
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }
}
