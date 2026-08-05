<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Platform-tool throttle
    |--------------------------------------------------------------------------
    |
    | Per-(agent, provider) caps for `platform_app` tools — the ones credentialed
    | from config and therefore shared by every tenant. Caps are per PROVIDER, not
    | per tool, so several tools declaring the same provider draw down one bucket.
    | 0 disables that window.
    |
    | The two windows do different jobs and both are needed: `per_minute` absorbs a
    | burst, `per_day` is the actual cost ceiling.
    |
    | ⚠️ Size per_minute for CONCURRENT work, not for one agent working politely.
    | Upstream this sat at 10/min, which read like a sensible burst limiter until a
    | single new account fired several workflows at once against the same shared
    | bucket: sibling work starved, one chat turn had 11 of its 24 calls rejected,
    | and it dead-ended against its step budget with nothing in the logs that looked
    | like a rate-limit problem. Before tightening this, work out how many concurrent
    | turns can legitimately want the same provider.
    |
    */
    'throttle' => [
        'platform' => [
            'per_minute' => (int) env('AGENT_PLATFORM_TOOL_PER_MINUTE', 60),
            'per_day' => (int) env('AGENT_PLATFORM_TOOL_PER_DAY', 600),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Capacity thresholds
    |--------------------------------------------------------------------------
    |
    | Read by `agents:check-capacity`. These defaults describe someone else's box —
    | re-derive them from your own php-fpm worker count and queue worker pool.
    |
    | `inflight_chat_warn` is the one to think about: each browser tailing a live
    | turn holds a php-fpm worker for the entire turn, so this ceiling arrives while
    | the machine still looks idle — low CPU, every worker blocked on a model.
    |
    */
    'capacity' => [
        'inflight_chat_warn' => (int) env('AGENT_INFLIGHT_CHAT_WARN', 20),
        'queue_depth_warn' => (int) env('AGENT_QUEUE_DEPTH_WARN', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Required external binaries
    |--------------------------------------------------------------------------
    |
    | Binaries the runtime shells out to, mapped to what breaks without them. Read
    | by `agents:check-binaries`, which EXECUTES each one rather than checking the
    | filesystem — a binary that is present but not executable (mode 644, wrong
    | arch, missing shared object) passes a file-exists check and fails every call.
    |
    | Empty by default: the kernel itself shells out to nothing. Add entries as your
    | tools acquire dependencies, and phrase the value as the user-visible loss, not
    | the internal one — that is what makes the alert actionable.
    |
    */
    'required_binaries' => [
        // 'ffprobe' => 'video duration checks in the media tools',
    ],
];
