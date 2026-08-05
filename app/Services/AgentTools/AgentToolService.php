<?php

declare(strict_types=1);

namespace App\Services\AgentTools;

use App\Enums\IntegrationProvider;
use App\Logging\LogContext;
use App\Models\AgentToolLog;
use App\Models\AiEmployee;
use App\Services\AgentTools\Contracts\AgentTool;
use App\Services\Billing\ToolUsageSink;
use App\Services\IntegrationService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AgentToolService
{
    private const THROTTLE_WINDOWS = [
        ['name' => 'min', 'decay' => 60, 'config' => 'agent.throttle.platform.per_minute'],
        ['name' => 'day', 'decay' => 86400, 'config' => 'agent.throttle.platform.per_day'],
    ];

    /**
     * Cap on persisted response bodies. Big responses (Shopify orders pages,
     * GA4 row dumps) are truncated with a marker so the receipt page can flag
     * it. Doesn't affect what the agent sees — only what we store for audit.
     */
    private const RESPONSE_BODY_MAX_BYTES = 65536;

    /** @var array<string, AgentTool> */
    private array $tools = [];

    public function __construct(
        private readonly IntegrationService $integrationService,
        private readonly ToolUsageSink $usageSink,
    ) {
        // One registry per process, built from config. Every entry is resolved
        // through the container, so a tool may declare constructor dependencies
        // (an API client, a repository) like any other service.
        //
        // ⚠️ A tool listed here is registered but NOT necessarily reachable: an
        // agent only sees it once the credential gate in toolsFor() passes for its
        // provider. Adding a class to config is half of shipping a tool; the other
        // half is a connected integration (or a `platform_app` provider, which is
        // credentialed from config and therefore always on).
        foreach ((array) config('tools.registered', []) as $class) {
            if (! is_string($class) || $class === '') {
                continue;
            }

            $tool = app($class);
            if (! $tool instanceof AgentTool) {
                throw new \InvalidArgumentException(
                    "config('tools.registered') entry [{$class}] does not implement ".AgentTool::class.'.',
                );
            }

            $this->register($tool);
        }
    }

    public function register(AgentTool $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /**
     * Look up the registered tool that backs a given integration provider.
     *
     * Used by the integrations dashboard to discover what actions a connected
     * integration exposes (so users can toggle them on/off). Returns null for
     * providers without a corresponding tool registration (e.g. channel-only
     * providers like Slack).
     */
    public function findToolByProvider(IntegrationProvider $provider): ?AgentTool
    {
        foreach ($this->tools as $tool) {
            if ($tool->provider() === $provider) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * List tools available to this employee.
     *
     * Tools backed by `platform_app` providers (e.g. Reddit, ScrapeCreators) are always
     * available — they use platform-wide credentials from config, no per-employee Integration
     * row required. Tools backed by oauth / api_key / shopify_app providers are only
     * available when the employee has an active integration.
     *
     * @return array<int, array{name: string, label: string, actions: array<int, string>}>
     */
    public function listTools(AiEmployee $employee): array
    {
        return collect($this->toolsFor($employee))
            ->map(fn (AgentTool $tool) => [
                'name' => $tool->name(),
                'label' => $tool->label(),
                'actions' => $tool->actions(),
            ])
            ->values()
            ->all();
    }

    /**
     * The tool INSTANCES this employee may use — platform apps always,
     * integration-backed tools only while the integration is active. The
     * single gate shared by the VM proxy list and the in-process SDK
     * registry (ADR-0024 §5), so both cohorts see identical surfaces.
     *
     * @return array<int, AgentTool>
     */
    public function toolsFor(AiEmployee $employee): array
    {
        return collect($this->tools)
            ->filter(function (AgentTool $tool) use ($employee) {
                if ($tool->provider()->isPlatformApp()) {
                    return true;
                }

                return $employee->integrations()
                    ->where('provider', $tool->provider())
                    ->where('is_active', true)
                    ->exists();
            })
            ->values()
            ->all();
    }

    /**
     * Dispatch an action to a registered tool, scrub the response, and log it.
     *
     * @return array<string, mixed>
     */
    /** @param array<string, mixed> $params */
    public function executeAction(
        AiEmployee $employee,
        string $toolName,
        string $actionName,
        array $params,
        string $sourceIp,
        ?string $sessionId = null,
        ?string $requestId = null,
    ): array {
        return LogContext::scope([
            'subsystem' => 'integration',
            'integration' => $toolName,
            'action' => $actionName,
            'employee_id' => $employee->id,
            'user_id' => $employee->user_id,
            'session_id' => $sessionId,
            'request_id' => $requestId,
        ], function () use ($employee, $toolName, $actionName, $params, $sourceIp, $sessionId, $requestId): array {
            $tool = $this->tools[$toolName] ?? null;
            abort_unless($tool !== null, 404, "Unknown tool: {$toolName}");
            abort_unless(in_array($actionName, $tool->actions(), true), 404, "Unknown action: {$actionName}");

            $this->ensureActionNotDisabled($employee, $tool, $actionName, $sourceIp, $sessionId, $requestId);

            $this->ensurePlatformProviderNotThrottled($employee, $tool, $actionName, $sourceIp, $sessionId, $requestId);

            $credentials = $this->resolveCredentials($employee, $tool);

            // Start this call's usage accounting clean. A metered tool client pushes
            // into the sink as the tool (and any tools it fans out to) run; we drain
            // it after the call, so usage nested inside an orchestrating tool is
            // attributed to the call that caused it rather than lost.
            $this->usageSink->reset();

            try {
                $result = $tool->execute($employee, $actionName, $params, $credentials);
            } catch (ConnectionException $e) {
                // Upstream timed out / DNS-failed / refused. Return a parseable
                // JSON envelope (HTTP 200, same shape every tool result uses)
                // rather than letting the exception bubble to a non-JSON 500.
                // The sandboxed agent fetches tool results with `curl` and
                // `json.load`s them, so an HTML error page surfaces as an
                // unparseable failure (this is what broke the trend/competitor
                // runs when the dev tunnel was flaky). The 504 status_code in
                // the envelope tells the agent it was an upstream failure.
                $result = [
                    'error' => 'Upstream request failed: '.$e->getMessage(),
                    'status' => 504,
                    '_meta' => ['method' => 'POST', 'target_url' => '', 'status_code' => 504],
                ];
            }

            // Extract optional HTTP metadata + Apify billing from tool result,
            // then strip both so the agent never sees them.
            $meta = $result['_meta'] ?? [];
            unset($result['_meta']);

            // A tool may also report its own cost inline, for a backend whose price
            // is fixed and known at call time and so never goes through the sink.
            $billing = $result['_billing'] ?? [];
            unset($result['_billing']);

            // Drain this call's metered backend usage, captured by the tool clients
            // during execute() above — including any fired by tools this tool
            // fanned out to.
            $usageEntries = $this->usageSink->entries();
            $auditUsageUsd = $this->usageSink->totalUsd();
            if ($auditUsageUsd <= 0.0) {
                $auditUsageUsd = isset($billing['usage_total_usd']) ? (float) $billing['usage_total_usd'] : 0.0;
            }

            // Scrub credentials from the response
            $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $scrubbed = $this->scrubLeakedCredentials((string) $json, $employee);
            $result = json_decode($scrubbed['body'], true) ?? $result;

            $statusCode = $meta['status_code'] ?? null;
            $errorMessage = $statusCode !== null && $statusCode >= 400
                ? $this->extractErrorMessage($result)
                : null;

            // Mint the receipt id up front so the agent can paste the verify
            // link in its Sources footer without round-tripping the DB. The
            // short alias keeps Slack messages short — the controller maps
            // it back to the canonical employee-scoped URL on click.
            $receiptId = (string) Str::uuid();
            // $receiptUrl = route('receipts.short', ['receipt' => $receiptId]);

            // Audit log (also persists request + response bodies for the receipt page).
            $this->logProxyCall(
                employee: $employee,
                toolName: $toolName,
                actionName: $actionName,
                method: $meta['method'] ?? 'POST',
                targetUrl: $meta['target_url'] ?? '',
                statusCode: $statusCode,
                responseSize: $meta['response_size'] ?? null,
                durationMs: $meta['duration_ms'] ?? null,
                sourceIp: $sourceIp,
                credentialsLeaked: $scrubbed['leaked'],
                sessionId: $sessionId,
                requestId: $requestId,
                errorMessage: $errorMessage,
                receiptId: $receiptId,
                requestParams: $this->sanitizeParamsForStorage($params),
                responseBody: $this->truncateForStorage($result),
                usageTotalUsd: $auditUsageUsd > 0.0 ? $auditUsageUsd : null,
                usageEntries: $usageEntries !== [] ? $usageEntries : null,
            );

            return $result;
        });
    }

    /**
     * Reject the call (403) when the user has disabled this action for the
     * employee's integration. Logs to agent_tool_logs so users can see in the
     * audit feed that their agent attempted a disabled action. Skipped for
     * platform_app tools — they have no per-employee integration row to toggle.
     */
    private function ensureActionNotDisabled(
        AiEmployee $employee,
        AgentTool $tool,
        string $actionName,
        string $sourceIp,
        ?string $sessionId,
        ?string $requestId,
    ): void {
        if ($tool->provider()->isPlatformApp()) {
            return;
        }

        $integration = $employee->integrations()
            ->where('provider', $tool->provider())
            ->where('is_active', true)
            ->first();

        // No integration → let resolveCredentials produce the 422; don't pre-empt.
        if ($integration === null) {
            return;
        }

        $disabled = $integration->disabled_actions ?? [];
        if (! in_array($actionName, $disabled, true)) {
            return;
        }

        $message = "Action '{$actionName}' is disabled for {$tool->name()} in the dashboard.";

        $this->logProxyCall(
            employee: $employee,
            toolName: $tool->name(),
            actionName: $actionName,
            method: 'POST',
            targetUrl: '',
            statusCode: 403,
            responseSize: null,
            durationMs: null,
            sourceIp: $sourceIp,
            sessionId: $sessionId,
            requestId: $requestId,
            errorMessage: $message,
        );

        abort(403, $message);
    }

    /**
     * Throttle platform_app tools per (employee, provider). Tools sharing a provider
     * share a bucket so they share the upstream credit pool (e.g. one SCRAPECREATORS
     * bucket covers all seven per-platform discovery + ad-library tools). Throttle
     * hits get a 429 row in agent_tool_logs for audit.
     */
    private function ensurePlatformProviderNotThrottled(
        AiEmployee $employee,
        AgentTool $tool,
        string $actionName,
        string $sourceIp,
        ?string $sessionId,
        ?string $requestId,
    ): void {
        if (! $tool->provider()->isPlatformApp()) {
            return;
        }

        $providerKey = $tool->provider()->value;

        foreach (self::THROTTLE_WINDOWS as $window) {
            $limit = (int) config($window['config']);
            if ($limit <= 0) {
                continue;
            }

            $key = "agent_tool_throttle:{$employee->id}:{$providerKey}:{$window['name']}";

            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $retryAfter = RateLimiter::availableIn($key);

                $this->logProxyCall(
                    employee: $employee,
                    toolName: $tool->name(),
                    actionName: $actionName,
                    method: 'POST',
                    targetUrl: '',
                    statusCode: 429,
                    responseSize: null,
                    durationMs: null,
                    sourceIp: $sourceIp,
                    sessionId: $sessionId,
                    requestId: $requestId,
                    errorMessage: "Throttled: {$providerKey} {$window['name']} limit ({$limit}) reached. Retry in {$retryAfter}s.",
                );

                abort(429, "Tool '{$tool->name()}' throttled — {$providerKey} {$window['name']} cap ({$limit}) reached. Retry in {$retryAfter}s.");
            }

            RateLimiter::hit($key, $window['decay']);
        }
    }

    /**
     * Resolve credentials for a tool from the employee's active integration.
     *
     * Returns the full credentials array (access tokens, property IDs, store domains, etc.).
     * For OAuth integrations, auto-refreshes the token if it expires within 5 minutes.
     *
     * @return array<string, mixed>
     */
    public function resolveCredentials(AiEmployee $employee, AgentTool $tool, bool $forceRefresh = false): array
    {
        // Platform-level tools read credentials from config in execute(); no per-employee row needed.
        if ($tool->provider()->isPlatformApp()) {
            return [];
        }

        $integration = $employee->integrations()
            ->where('provider', $tool->provider())
            ->where('is_active', true)
            ->first();

        abort_unless($integration !== null, 422, "Integration not connected for {$tool->name()}");

        if ($integration->isOAuth() && ($forceRefresh || $integration->needsRefresh())) {
            $integration = $this->integrationService->refreshToken($integration);
        }

        $credentials = $integration->credentials ?? [];

        // Outlook can operate on a single shared mailbox the user picked in the
        // integrations card. Surface it alongside the token so OutlookTool can
        // target /users/{mailbox} instead of /me. Stored plaintext (not a secret),
        // so it's merged here rather than living inside the encrypted blob.
        if ($integration->selected_mailbox !== null && $integration->selected_mailbox !== '') {
            $credentials['mailbox'] = $integration->selected_mailbox;
        }

        return $credentials;
    }

    /**
     * Execute a request with automatic 401 retry (refresh credentials and retry once).
     *
     * The callback receives the current credentials array. On 401, credentials are
     * force-refreshed and the callback is invoked again with the new credentials.
     *
     * @param  Closure(array<string, mixed>): Response  $makeRequest
     */
    public function withRetry(AiEmployee $employee, AgentTool $tool, Closure $makeRequest): Response
    {
        $credentials = $this->resolveCredentials($employee, $tool);
        $response = $makeRequest($credentials);

        if ($response->status() === 401) {
            $credentials = $this->resolveCredentials($employee, $tool, forceRefresh: true);
            $response = $makeRequest($credentials);
        }

        return $response;
    }

    /**
     * Scrub leaked credentials from a response body.
     *
     * Performs exact-match replacement for known credential values (>= 8 chars)
     * and regex-based replacement for common credential formats.
     *
     * @return array{body: string, leaked: bool}
     */
    public function scrubLeakedCredentials(string $body, AiEmployee $employee): array
    {
        $leaked = false;

        // 1. Exact match replacement for known credential values
        $secrets = $this->collectAllSecretValues($employee);

        foreach ($secrets as $secret) {
            if (strlen($secret) >= 8 && str_contains($body, $secret)) {
                $body = str_replace($secret, '[REDACTED]', $body);
                $leaked = true;
            }
        }

        // 2. Regex patterns for common credential formats
        $patterns = [
            '/xoxb-[0-9A-Za-z-]+/',          // Slack bot tokens
            '/xoxp-[0-9A-Za-z-]+/',          // Slack user tokens
            '/sk-[a-zA-Z0-9]{20,}/',         // OpenAI-style API keys
            '/shpat_[a-f0-9]{32}/',          // Shopify access tokens
            '/shpss_[a-f0-9]{32}/',          // Shopify shared secrets
            '/ya29\.[A-Za-z0-9_-]+/',        // Google OAuth access tokens
            '/EAAG[A-Za-z0-9]+/',            // Meta/Facebook access tokens
            '/api_token=[^&\s]+/',           // Judge.me credentials in URLs
            '/shop_domain=[^&\s]+/',         // Judge.me shop domain in URLs
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, (string) $body)) {
                $body = (string) preg_replace($pattern, '[REDACTED]', (string) $body);
                $leaked = true;
            }
        }

        return ['body' => $body, 'leaked' => $leaked];
    }

    /**
     * Log a proxied tool request to the audit table.
     */
    /**
     * @param  array<string, mixed>|null  $requestParams
     * @param  array<string, mixed>|null  $responseBody
     * @param  list<array{source: string, units: int, usd: float, meta: array<string, mixed>}>|null  $usageEntries
     */
    public function logProxyCall(
        AiEmployee $employee,
        string $toolName,
        string $actionName,
        string $method,
        string $targetUrl,
        ?int $statusCode,
        ?int $responseSize,
        ?int $durationMs,
        string $sourceIp,
        bool $credentialsLeaked = false,
        ?string $sessionId = null,
        ?string $requestId = null,
        ?string $errorMessage = null,
        ?string $receiptId = null,
        ?array $requestParams = null,
        ?array $responseBody = null,
        ?float $usageTotalUsd = null,
        ?array $usageEntries = null,
    ): void {
        $sanitizedUrl = strtok($targetUrl, '?') ?: '';

        // The tool has already run and produced its result by the time we log; a
        // failed audit write must NEVER surface to the agent as a tool error.
        // Swallow + report so the miss is visible without breaking the call.
        try {
            AgentToolLog::create([
                'ai_employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'tool_name' => $toolName,
                'action_name' => $actionName,
                // Cap to the column width (varchar(255)): a laravel-cohort session
                // id can run long, and an overflow here would otherwise throw
                // (parity with the error_message cap below).
                'session_id' => $sessionId !== null ? mb_substr($sessionId, 0, 255) : null,
                'request_id' => $requestId,
                'receipt_id' => $receiptId,
                'method' => $method,
                'target_url' => $sanitizedUrl,
                'status_code' => $statusCode,
                'response_size' => $responseSize,
                'duration_ms' => $durationMs,
                'source_ip' => $sourceIp,
                'credentials_leaked' => $credentialsLeaked,
                'error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 500) : null,
                'request_params' => $requestParams,
                'response_body' => $responseBody,
                'usage_total_usd' => $usageTotalUsd,
                'usage_entries' => $usageEntries,
            ]);
        } catch (QueryException $e) {
            // A tool call can outlive the agent that fired it: a queued research
            // job (or an in-flight turn) may still be hitting an upstream API when
            // the employee — or its owning user — is hard-deleted (a first-plan
            // e2e teardown, `ResetUser`, an eval owner delete). `ai_employee_id`
            // cascades the row away, so this audit insert then fails a 23000
            // integrity-constraint violation. That's expected and unactionable —
            // the row genuinely cannot be written against a gone agent — so log it
            // quietly instead of paging. Any other DB error is a real audit-write
            // bug and still reports.
            if ($e->getCode() === '23000') {
                Log::info('Skipped tool-log write: agent no longer exists', [
                    'ai_employee_id' => $employee->id,
                    'tool' => $toolName,
                    'action' => $actionName,
                ]);

                return;
            }

            report($e);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Request params go into the agent_tool_logs JSON column — file uploads
     * (whisper transcribe, image-gen edit) aren't JSON-encodable, so replace
     * them with a small descriptor instead of crashing the audit write.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function sanitizeParamsForStorage(array $params): array
    {
        foreach ($params as $key => $value) {
            if ($value instanceof \Illuminate\Http\UploadedFile) {
                $params[$key] = [
                    '_uploaded_file' => $value->getClientOriginalName(),
                    'size_bytes' => $value->getSize(),
                    'mime' => $value->getMimeType(),
                ];
            } elseif (is_array($value)) {
                // e.g. image-gen edit's reference_files[] — uploads can nest.
                $params[$key] = $this->sanitizeParamsForStorage($value);
            }
        }

        return $params;
    }

    /**
     * Cap stored response bodies so observability doesn't dominate storage.
     * The agent still got the full payload; this only affects what we persist
     * for the receipt page.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function truncateForStorage(array $result): array
    {
        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false && strlen($encoded) <= self::RESPONSE_BODY_MAX_BYTES) {
            return $result;
        }

        return [
            '_truncated' => true,
            '_truncated_at_bytes' => self::RESPONSE_BODY_MAX_BYTES,
            '_original_size_bytes' => $encoded !== false ? strlen($encoded) : null,
        ];
    }

    /**
     * Pull a short error message out of a scrubbed tool response.
     *
     * @param  array<string, mixed>  $result
     */
    private function extractErrorMessage(array $result): ?string
    {
        $candidates = [
            $result['error'] ?? null,
            $result['message'] ?? null,
            $result['error_description'] ?? null,
            $result['data']['error'] ?? null,
            $result['data']['message'] ?? null,
            $result['data']['errors'][0]['message'] ?? null,
            $result['data']['errors'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
            if (is_array($candidate) && $candidate !== []) {
                return (string) json_encode($candidate);
            }
        }

        return null;
    }

    /**
     * Every credential value that must never appear in a tool response.
     *
     * Three sources, and all three matter — a secret missed here is a secret the
     * agent can read back out of an upstream error body and then repeat in chat:
     *
     *  1. the employee's own active integration credentials (tokens, API keys);
     *  2. platform-level secrets named in `tools.scrubbed_config_secrets`. ⚠️ When
     *     you add a config secret that a tool sends upstream, add its key here too
     *     — nothing detects the omission, and the failure is silent until it isn't;
     *  3. the agent's LiteLLM virtual key.
     *
     * @return array<int, string>
     */
    private function collectAllSecretValues(AiEmployee $employee): array
    {
        $secrets = [];

        foreach ($employee->integrations()->where('is_active', true)->get() as $integration) {
            $creds = $integration->credentials ?? [];
            foreach (['access_token', 'refresh_token', 'api_key', 'bot_token'] as $key) {
                if (! empty($creds[$key])) {
                    $secrets[] = $creds[$key];
                }
            }
        }

        foreach ((array) config('tools.scrubbed_config_secrets', []) as $configKey) {
            $value = config((string) $configKey);
            if (is_string($value) && $value !== '') {
                $secrets[] = $value;
            }
        }

        if (! empty($employee->litellm_key)) {
            $secrets[] = (string) $employee->litellm_key;
        }

        return array_values(array_unique(array_filter($secrets)));
    }
}
