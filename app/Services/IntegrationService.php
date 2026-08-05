<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\IntegrationProvider;
use App\Models\AiEmployee;
use App\Models\Integration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Per-agent integration credentials: connect, refresh, validate, disconnect.
 *
 * This is the generic half of what upstream was a 3,845-line class carrying a bespoke
 * method set per vendor — token exchange, account lookup, property pickers, scope
 * quirks, one-off callback parsers. Vendors differ enough in detail that those parts
 * belong in each vendor's own class, but the SHAPE is the same for all of them, and
 * that shape is what ships here:
 *
 *   1. api_key providers — store the key, mark active.
 *   2. oauth providers — build an authorize URL with a one-time `state`, then trade
 *      the returned code for tokens.
 *   3. Refresh an expiring access token before use.
 *   4. Validate what is stored; disconnect and clear it.
 *
 * Per-provider endpoints and scopes come from `config('services.<provider>')`. To add
 * a provider: add the config block, add a case to {@see IntegrationProvider}, and (if
 * the agent should be able to call it) a tool that declares that provider.
 *
 * ## Two things worth inheriting
 *
 * **State is server-side and single-use.** It lives in the cache rather than signed
 * into the URL, because the callback can land on a different app instance than the
 * redirect and must still verify. `Cache::pull()` burns it: a replayed callback is
 * either a bug or an attack, and both should fail closed.
 *
 * **A stored token is not a working token.** {@see validate()} exists because
 * providers revoke out from under you — the user uninstalls the app, an admin pulls
 * the grant, an unused refresh token lapses. A row that reads `is_active` over a dead
 * credential makes the agent offer a tool that fails on every call, which the user
 * experiences as the agent being broken rather than the connection being stale.
 */
class IntegrationService
{
    /** How long an in-flight OAuth `state` stays redeemable. */
    private const STATE_TTL_SECONDS = 900;

    /** Refresh an access token this long before it actually expires. */
    private const REFRESH_SKEW_SECONDS = 300;

    /**
     * Store an API key for an api_key-style provider.
     *
     * Replaces any existing row for the same (agent, provider) rather than adding a
     * second — two active credentials for one provider means the tool layer picks
     * arbitrarily, and which one it picked is invisible when the wrong one fails.
     */
    public function connectApiKey(AiEmployee $employee, IntegrationProvider $provider, string $apiKey): Integration
    {
        $apiKey = trim($apiKey);
        abort_if($apiKey === '', 422, 'An API key is required.');
        abort_unless($provider->authType() === 'api_key', 422, "{$provider->label()} does not connect with an API key.");

        /** @var Integration $integration */
        $integration = $employee->integrations()->updateOrCreate(
            ['provider' => $provider->value],
            [
                'auth_type' => 'api_key',
                'credentials' => ['api_key' => $apiKey],
                'is_active' => true,
                'status' => 'connected',
                'error_message' => null,
                'connected_at' => now(),
                'expires_at' => null,
            ],
        );

        return $integration;
    }

    /**
     * Begin an OAuth flow: mint a single-use state, remember which agent it belongs
     * to, and return the provider's authorize URL.
     */
    public function initiateOAuth(AiEmployee $employee, IntegrationProvider $provider): string
    {
        abort_unless($provider->authType() === 'oauth', 422, "{$provider->label()} does not use OAuth.");

        $config = $this->providerConfig($provider);
        $state = Str::random(40);

        // Carries the agent id, because the callback URL cannot be trusted to.
        Cache::put(
            $this->stateKey($state),
            ['employee_id' => $employee->id, 'provider' => $provider->value],
            self::STATE_TTL_SECONDS,
        );

        return $config['authorize_url'].'?'.http_build_query([
            'client_id' => $config['client_id'],
            'redirect_uri' => $this->redirectUri($provider),
            'response_type' => 'code',
            'scope' => (string) ($config['scopes'] ?? ''),
            'state' => $state,
        ]);
    }

    /**
     * Complete an OAuth flow: verify and burn the state, exchange the code, store the
     * tokens.
     *
     * @param  array<string, mixed>  $callbackData  the provider's query parameters
     */
    public function handleOAuthCallback(IntegrationProvider $provider, array $callbackData): Integration
    {
        $state = (string) ($callbackData['state'] ?? '');
        $code = (string) ($callbackData['code'] ?? '');

        abort_if($state === '' || $code === '', 422, 'The provider did not return a code and state.');

        // pull(), not get() — single use.
        $stored = Cache::pull($this->stateKey($state));
        abort_if(! is_array($stored), 422, 'This authorization link has expired. Please start again.');
        abort_unless(($stored['provider'] ?? null) === $provider->value, 422, 'Authorization state does not match this provider.');

        /** @var AiEmployee $employee */
        $employee = AiEmployee::query()->findOrFail($stored['employee_id']);
        $tokens = $this->exchangeCode($provider, $code);

        /** @var Integration $integration */
        $integration = $employee->integrations()->updateOrCreate(
            ['provider' => $provider->value],
            [
                'auth_type' => 'oauth',
                'credentials' => array_filter([
                    'access_token' => $tokens['access_token'] ?? null,
                    'refresh_token' => $tokens['refresh_token'] ?? null,
                ]),
                'is_active' => true,
                'status' => 'connected',
                'error_message' => null,
                'connected_at' => now(),
                'expires_at' => isset($tokens['expires_in'])
                    ? now()->addSeconds((int) $tokens['expires_in'])
                    : null,
            ],
        );

        return $integration;
    }

    /**
     * Refresh an expiring OAuth access token in place.
     *
     * A no-op when there is no refresh token or expiry is not near, so it is safe to
     * call before any use. On failure the row is marked `expired` with the reason
     * rather than left reading `connected`.
     */
    public function refreshToken(Integration $integration): Integration
    {
        $refreshToken = $integration->credentials['refresh_token'] ?? null;
        if (! is_string($refreshToken) || $refreshToken === '') {
            return $integration;
        }

        if (! $this->needsRefresh($integration)) {
            return $integration;
        }

        $config = $this->providerConfig($integration->provider);

        $response = Http::asForm()->post((string) $config['token_url'], [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
        ]);

        if ($response->failed()) {
            Log::warning('integration_refresh_failed', [
                'integration_id' => $integration->id,
                'provider' => $integration->provider->value,
                'status' => $response->status(),
            ]);

            $integration->update([
                'status' => 'expired',
                'error_message' => "Token refresh failed ({$response->status()}). Reconnect this integration.",
            ]);

            return $integration;
        }

        $tokens = (array) $response->json();

        $integration->update([
            'credentials' => array_filter([
                'access_token' => $tokens['access_token'] ?? null,
                // Providers that rotate refresh tokens return a new one; those that
                // don't return none at all, and dropping the old one in that case
                // strands the integration on its NEXT refresh — a failure that shows
                // up an hour later, nowhere near this code.
                'refresh_token' => $tokens['refresh_token'] ?? $refreshToken,
            ]),
            'status' => 'connected',
            'error_message' => null,
            'expires_at' => isset($tokens['expires_in'])
                ? now()->addSeconds((int) $tokens['expires_in'])
                : null,
        ]);

        return $integration->refresh();
    }

    /** Whether this integration's access token is expired, or close enough to it. */
    public function needsRefresh(Integration $integration): bool
    {
        $expiresAt = $integration->expires_at;

        return $expiresAt !== null && $expiresAt->subSeconds(self::REFRESH_SKEW_SECONDS)->isPast();
    }

    /**
     * Is the stored credential still accepted by the provider? Marks the row either
     * way, so the UI and the tool gate agree.
     *
     * ⚠️ Returns true for a provider with no configured `validate_url`. That means
     * "unverifiable", which is not the same as "verified" — do not present it to a
     * user as a successful check.
     */
    public function validate(Integration $integration): bool
    {
        $config = $this->providerConfig($integration->provider);
        $validateUrl = $config['validate_url'] ?? null;

        if (! is_string($validateUrl) || $validateUrl === '') {
            return true;
        }

        $this->refreshToken($integration);

        $token = $integration->credentials['access_token'] ?? $integration->credentials['api_key'] ?? '';
        $response = Http::withToken((string) $token)->timeout(15)->get($validateUrl);

        if ($response->successful()) {
            if ($integration->status !== 'connected') {
                $integration->update(['status' => 'connected', 'error_message' => null]);
            }

            return true;
        }

        $integration->update([
            'status' => 'error',
            'error_message' => "The provider rejected the stored credential ({$response->status()}).",
        ]);

        return false;
    }

    /**
     * Disconnect: deactivate and CLEAR the credentials.
     *
     * The row survives, so per-action toggles and connection history are not lost if
     * the user reconnects. The secrets do not — a disconnected integration still
     * holding a live token is a credential nobody believes exists any more.
     */
    public function disconnect(Integration $integration): void
    {
        $integration->update([
            'credentials' => [],
            'is_active' => false,
            'status' => 'disconnected',
            'error_message' => null,
            'expires_at' => null,
        ]);
    }

    /** The OAuth redirect URI that must be registered with the provider. */
    public function redirectUri(IntegrationProvider $provider): string
    {
        return route('integrations.callback', ['provider' => $provider->value]);
    }

    /**
     * Trade an authorization code for tokens.
     *
     * @return array<string, mixed>
     */
    private function exchangeCode(IntegrationProvider $provider, string $code): array
    {
        $config = $this->providerConfig($provider);

        $response = Http::asForm()->post((string) $config['token_url'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri($provider),
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
        ]);

        abort_if($response->failed(), 422, "Could not complete the {$provider->label()} connection ({$response->status()}).");

        $tokens = (array) $response->json();
        abort_if(! isset($tokens['access_token']), 422, "{$provider->label()} did not return an access token.");

        return $tokens;
    }

    /**
     * The provider's config block, with the keys an OAuth flow needs asserted
     * present. Failing loudly here beats building an authorize URL around a blank
     * client_id — the provider answers that with an opaque error page that tells the
     * user nothing and tells you less.
     *
     * @return array<string, mixed>
     */
    private function providerConfig(IntegrationProvider $provider): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('services.'.$provider->value, []);

        $required = $provider->authType() === 'oauth'
            ? ['client_id', 'client_secret', 'authorize_url', 'token_url']
            : [];

        foreach ($required as $key) {
            if (empty($config[$key])) {
                abort(500, "{$provider->label()} is not configured: services.{$provider->value}.{$key} is missing.");
            }
        }

        return $config;
    }

    private function stateKey(string $state): string
    {
        return "integration-oauth-state:{$state}";
    }

    /**
     * The flash message shown after a connection attempt lands.
     *
     * @param  list<Integration>  $integrations
     */
    public static function flashMessageFor(array $integrations, string $providerLabel): string
    {
        return $integrations === []
            ? "Could not connect {$providerLabel}."
            : "{$providerLabel} connected.";
    }
}
