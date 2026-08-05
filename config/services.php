<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | LiteLLM proxy — required
    |--------------------------------------------------------------------------
    |
    | The runtime talks to a LiteLLM proxy, never to a model vendor directly. Two
    | kinds of key live behind it:
    |
    |  - a PER-AGENT virtual key, minted by LiteLlmKeyService, carrying that agent's
    |    own rate limits and daily budget;
    |  - one PLATFORM key for app-level LLM work that is not attributable to a single
    |    agent.
    |
    | The per-agent daily budget is the real spend ceiling in this architecture: it
    | is enforced by the proxy, so it holds even when application-side accounting is
    | wrong or absent. Set it deliberately.
    |
    */
    'litellm' => [
        'master_key' => env('LITELLM_MASTER_KEY'),
        'base_url' => env('LITELLM_BASE_URL', 'http://127.0.0.1:4000'),
        'platform_key' => env('LITELLM_PLATFORM_KEY'),

        // Per-agent key limits. LiteLLM (non-Enterprise) enforces exactly ONE budget
        // window per key, so this is the daily one — the tighter choice.
        'default_rpm' => (int) env('LITELLM_DEFAULT_RPM', 60),
        'default_tpm' => (int) env('LITELLM_DEFAULT_TPM', 2_000_000),
        'default_parallel' => (int) env('LITELLM_DEFAULT_PARALLEL', 8),
        'default_daily_budget' => (float) env('LITELLM_DEFAULT_DAILY_BUDGET', 5),

        // Idle-watchdog on the LLM stream, in seconds of byte-level silence.
        //
        // ⚠️ Do not tighten this to a "reasonable request timeout". Reasoning models
        // routinely go well over a minute between streamed chunks while thinking, and
        // a tight value kills those turns mid-thought — a failure that looks like a
        // model fault rather than a configuration one.
        'timeout_seconds' => (int) env('LITELLM_TIMEOUT_SECONDS', 300),

        // Per-call HTTP ceiling for non-streaming completions.
        'call_timeout' => (int) env('LITELLM_CALL_TIMEOUT', 90),

        /*
         * The model groups a newly-minted per-agent key is allowed to reach. These
         * are LiteLLM model-group names and must exist on YOUR proxy.
         *
         * ⚠️ This list is a SNAPSHOT taken at key-generation time. Adding an id here
         * affects only keys minted from now on — every already-minted agent key 403s
         * on the new id until LiteLlmKeyService::updateModels() runs for it. So
         * enabling a model for existing agents is two operations, and the one that is
         * easy to forget surfaces as a 403 that reads like a model fault.
         *
         * ⚠️ A model name routes every caller that can reach it. If your proxy is
         * shared, do not list a group that other traffic owns.
         */
        'default_models' => [
            'gpt-5.5',
        ],

        // Model groups used for image generation, if any.
        'image_models' => [],

        // Platform-key limits. Size for the widest legitimate fan-out you run:
        // under-sizing this produces throttling AT THE PROXY, which surfaces as
        // unrelated work failing rather than as a rate-limit you can attribute.
        'platform_models' => [
            'gpt-5.5',
        ],
        'platform_rpm' => (int) env('LITELLM_PLATFORM_RPM', 600),
        'platform_tpm' => (int) env('LITELLM_PLATFORM_TPM', 2_000_000),
        'platform_parallel' => (int) env('LITELLM_PLATFORM_PARALLEL', 24),
        'platform_daily_budget' => (float) env('LITELLM_PLATFORM_DAILY_BUDGET', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Web search backends (the web_search built-in)
    |--------------------------------------------------------------------------
    |
    | Which one is used is set by `agents.web.search_provider`.
    |
    */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Example integration providers
    |--------------------------------------------------------------------------
    |
    | One block per IntegrationProvider case. The keys IntegrationService asserts
    | for an oauth provider are client_id, client_secret, authorize_url and
    | token_url; `scopes` and `validate_url` are optional.
    |
    | These two are placeholders matching the example enum cases — replace them.
    |
    */
    'example_weather' => [
        // api_key providers store the key per agent, so nothing is needed here
        // except any platform-level secret the tool sends upstream. Whatever you add
        // here, also add its config key to `tools.scrubbed_config_secrets`.
        'api_key' => env('EXAMPLE_WEATHER_API_KEY'),
    ],

    'example_calendar' => [
        'client_id' => env('EXAMPLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('EXAMPLE_CALENDAR_CLIENT_SECRET'),
        'authorize_url' => env('EXAMPLE_CALENDAR_AUTHORIZE_URL'),
        'token_url' => env('EXAMPLE_CALENDAR_TOKEN_URL'),
        'scopes' => env('EXAMPLE_CALENDAR_SCOPES', 'calendar.read'),
        // Optional. Without it, validate() returns true meaning "unverifiable" —
        // which is not the same as verified, so do not show it to a user as a
        // successful check.
        'validate_url' => env('EXAMPLE_CALENDAR_VALIDATE_URL'),
    ],

];
