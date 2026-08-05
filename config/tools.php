<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Registered integration tools
    |--------------------------------------------------------------------------
    |
    | The tools AgentToolService puts in its registry, resolved through the
    | container at boot. Each class must implement
    | App\Services\AgentTools\Contracts\AgentTool — a class that doesn't is a
    | boot-time error, not a silently skipped entry.
    |
    | Registering a tool here does NOT make an agent able to call it. The
    | credential gate in AgentToolService::toolsFor() decides that: a tool whose
    | provider is `platform_app` is always available (its credentials come from
    | config), and any other tool appears only once the agent's owner has an
    | ACTIVE integration for that provider. If a tool you added is missing from
    | the agent's tool list, check the integration before you check this file.
    |
    | ExampleWeatherTool is a working template — copy it, don't extend it.
    |
    */
    'registered' => [
        App\Services\AgentTools\ExampleWeatherTool::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Config secrets to scrub from tool responses
    |--------------------------------------------------------------------------
    |
    | Config keys whose values must never reach the agent. Every tool response is
    | scanned for these before the agent sees it, because upstream APIs echo
    | credentials back in error bodies more often than you would expect — and an
    | agent that reads a key out of an error body will happily repeat it in chat.
    |
    | The agent's own integration credentials and its LiteLLM virtual key are
    | scrubbed automatically; this list is only for PLATFORM-level secrets that a
    | tool sends upstream.
    |
    | ⚠️ Adding a platform secret to config/services.php does not add it here.
    | Nothing detects the omission — no test fails, no warning fires — so the
    | scrub simply stops covering that secret. Add the key in both places.
    |
    */
    'scrubbed_config_secrets' => [
        'services.example_weather.api_key',
    ],
];
