<?php

return [

    // Default model for a freshly-created agent, read by every creation path.
    //
    // This is the ONLY place the platform default is written. Every creation path
    // reads it with no inline fallback of its own — upstream, five of them carried a
    // duplicate literal, which is a stale copy of this line waiting to happen.
    // `ai.providers.litellm.models.text.default` holds the same fact in BARE form
    // (no `litellm/` prefix) for the blank-model fallback in LlmProviderFactory;
    // ModelPinTest asserts the two agree, because nothing else would notice them
    // drifting apart.
    //
    // The value is a LiteLLM model-group name, not a vendor model id. Whatever you
    // put here must exist on your proxy.
    //
    // ⚠️ A model name routes every caller that can reach it. If your proxy is shared
    // with anything else, don't point this at a group that other traffic uses — you
    // will silently inherit its rate limits and its capacity problems.
    'default_model' => 'litellm/gpt-5.5',

    /*
    |--------------------------------------------------------------------------
    | Domain context sections
    |--------------------------------------------------------------------------
    |
    | App\Services\Agent\Contracts\ContextSection implementations injected into
    | the system prompt right after SOUL, in declared order. This is how a host app
    | grounds its agent in its own data without touching ContextBuilder.
    |
    | Read the contract before adding one: a section must be stable across a
    | conversation's turns (or it destroys prompt caching for the whole prefix), and
    | must return '' rather than a placeholder when it knows nothing (or the model
    | reasons from the placeholder as though it were a fact).
    |
    | ExampleBrandSection is a working template, deliberately left UNREGISTERED —
    | register it to see it land in the prompt.
    |
    */
    'context_sections' => [
        // App\Services\Agent\Context\ExampleBrandSection::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Turn Reliability Limits (ADR-0024 §4 · PRD Pinned defaults)
    |--------------------------------------------------------------------------
    |
    | Every bound the in-process loop enforces lives here, with one deliberate
    | exception: the per-turn step ceiling is hardcoded in the runner
    | (AgentTurnRunner::TURN_MAX_STEPS = 80), shared by chat + queued so the two
    | paths can never diverge. Breaches finalize the turn visibly (failed with a
    | reason), never a silent hang. Notes:
    | - llm idle / tool timeouts are enforced at the transport layer where
    |   possible; the wall clock is the in-process hard stop (PHP cannot
    |   preempt a synchronous call).
    |
    */

    'limits' => [
        'chat_wall_seconds' => (int) env('AGENTS_CHAT_WALL_SECONDS', 600),
        'queued_wall_seconds' => (int) env('AGENTS_QUEUED_WALL_SECONDS', 1800),
        // Top-level turns (chat + queued) share ONE hardcoded 80-step ceiling,
        // pinned in the runner as AgentTurnRunner::TURN_MAX_STEPS — deliberately
        // not env-tunable so the two paths can never diverge. Only the nested
        // subtask budget lives here.
        'subtask_max_steps' => (int) env('AGENTS_SUBTASK_MAX_STEPS', 20),
        // Stream idle cutoff: max seconds of BYTE-level silence on the LLM SSE
        // stream before the read aborts (OpenAiReasoningGateway::client sets it
        // as the Guzzle read_timeout). 2026-07-17 incident: a competitor-scan
        // turn went silent after its tools finished and burned its whole 31-min
        // job budget holding a background slot — nothing in-process can preempt
        // a blocked stream read, so the cutoff must live at the transport layer.
        'llm_idle_seconds' => (int) env('AGENTS_LLM_IDLE_SECONDS', 120),
        'tool_timeout_seconds' => (int) env('AGENTS_TOOL_TIMEOUT_SECONDS', 120),
        'tool_timeout_max_seconds' => (int) env('AGENTS_TOOL_TIMEOUT_MAX_SECONDS', 300),
        // Hard ceiling on a single tool result fed back into the turn (2026-07-15).
        // Discovery/ad-library tools return raw upstream API dumps — tiktok-discovery
        // was observed at 2.5 MB/call — which, accumulated across a multi-step
        // research turn, overflows the model's context window and dead-ends the
        // turn. AgentToolAdapter truncates anything above this to a lean notice, so
        // no single tool can blow the context. 32 KB is generous for a genuinely
        // lean result; the raw dumps get cut with a "narrow your query" signal.
        'max_tool_result_bytes' => (int) env('AGENTS_MAX_TOOL_RESULT_BYTES', 32000),
        // Leanness contract soft budget (ENG-697): a well-projected model-facing
        // result should sit comfortably below this — a ¼ of the hard cap. The CI
        // tripwire (LeannessContractTest) asserts every ProjectsForModel tool's
        // projection stays under it, and AgentToolAdapter::handle logs a warning
        // when a live result exceeds it (below the 32 KB hard cap, so capResult
        // stays quiet) — the early signal to make an un-projected tool lean
        // before it grows into a hard-cap truncation. `heavy_string_chars` is the
        // threshold above which a single string counts as an un-offloaded heavy
        // blob (raw dump / long body / signed-URL soup) the contract rejects.
        'tool_result_soft_budget_bytes' => (int) env('AGENTS_TOOL_RESULT_SOFT_BUDGET_BYTES', 8000),
        'heavy_string_chars' => (int) env('AGENTS_HEAVY_STRING_CHARS', 512),
        // Per-STEP context budget for the 4-tier guard (ENG-699), enforced in
        // OpenAiReasoningGateway::guardStepContextBudget on the growing $messages
        // BEFORE each step's request is built — tokens ESTIMATED via chars/4 so
        // we act before the doomed request, not after it returns. Measured from
        // prod agent_llm_calls: healthy post-07-15 research turns peak ~120k
        // tokens of context; the pre-cap 07-14/15 incident turns grew to
        // ~190-250k and died at the provider (gpt-5.5 window: 400k).
        //  - warn (Tier 1): inject ONE steer message ("wrap up / delegate to
        //    run_subtask") into the next step — set well above healthy.
        //  - max (Tier 2): clear the OLDEST tool-result CONTENTS to placeholders
        //    (keeping conversation history + the most-recent results) until the
        //    step fits; if it still can't, fail fast + visibly (Tier 3,
        //    TurnLimitExceededException) with headroom under the model window.
        // 0 disables a tier. gpt-5.x (openai-reasoning driver) only.
        'context_warn_tokens' => (int) env('AGENTS_CONTEXT_WARN_TOKENS', 200_000),
        'context_max_tokens' => (int) env('AGENTS_CONTEXT_MAX_TOKENS', 300_000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Observability detail capture (ADR-0024 §29/§35/§43, ENG-620)
    |--------------------------------------------------------------------------
    |
    | LLM-call and tool-run detail live in prunable DB side-tables. Full
    | prompts/responses/payloads are stored on a sample of turns (the rest keep
    | only a hash + summary + metrics) unless an agent has the per-agent debug
    | flag on, which forces full fidelity. `detail_sample_rate` is the fraction
    | of turns captured at full fidelity: >= 1.0 always, <= 0.0 never.
    | `detail_retention_days` bounds app:prune-agent-logs for both tables.
    |
    */

    'observability' => [
        'detail_sample_rate' => (float) env('AGENTS_OBSERVABILITY_SAMPLE_RATE', 0.1),
        'detail_retention_days' => (int) env('AGENTS_OBSERVABILITY_RETENTION_DAYS', 14),
        'response_summary_chars' => (int) env('AGENTS_OBSERVABILITY_SUMMARY_CHARS', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Agent Concurrency (ADR-0024 §7, amended)
    |--------------------------------------------------------------------------
    |
    | What survives of the old AgentTurnLock knobs (ENG-813 deleted the class):
    | per-agent slots now live in `admission` below, and NO turn is ever refused
    | outright — a turn that can't get a slot releases itself back to the queue
    | and waits (the "waiting for your agent" state), so nothing is dropped.
    | `queue_wait_seconds` bounds how long it may wait for a slot before it is
    | abandoned (its retryUntil / ShouldBeUnique window), and `backoff_seconds`
    | is the delay it re-queues with.
    |
    | Interactive turns re-queue on a much shorter fuse than background ones
    | (ENG-833): a human is watching the "waiting for your agent" loader, so the
    | 30s background backoff would show up as up to 30s of dead air between the
    | turn ahead finishing and this one starting. Bounded by the same
    | `queue_wait_seconds` window, so the shorter fuse only buys responsiveness.
    |
    */

    'locks' => [
        'backoff_seconds' => (int) env('AGENTS_LOCK_BACKOFF_SECONDS', 30),
        'interactive_backoff_seconds' => (int) env('AGENTS_LOCK_INTERACTIVE_BACKOFF_SECONDS', 5),
        'queue_wait_seconds' => (int) env('AGENTS_QUEUE_WAIT_SECONDS', 5400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agents-lane admission (ADR-0041 §C, ENG-816)
    |--------------------------------------------------------------------------
    |
    | Fixed per-band caps on the 8-worker Agents pool. The reserved floors fall
    | out of caps × pool size — scheduled ≤ 6 leaves 2 workers always reachable
    | only by user-awaited turns; interactive ≤ 7 leaves 1 always reachable only
    | by scheduled, so neither band can fully starve the other. Per-agent band
    | concurrency (2 + 2) succeeds the single `background_concurrency` knob.
    |
    | These replaced `locks.background_concurrency`, which is gone along with
    | AgentTurnLock (ENG-813): TurnAdmission is the only slot gate now, and every
    | turn — chat, CTA and cron — passes through it in the worker.
    |
    */

    'admission' => [
        'interactive_cap' => (int) env('AGENTS_ADMISSION_INTERACTIVE_CAP', 7),
        'scheduled_cap' => (int) env('AGENTS_ADMISSION_SCHEDULED_CAP', 6),
        'per_agent_interactive' => (int) env('AGENTS_ADMISSION_PER_AGENT_INTERACTIVE', 2),
        'per_agent_scheduled' => (int) env('AGENTS_ADMISSION_PER_AGENT_SCHEDULED', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat thread queue depth (ENG-833)
    |--------------------------------------------------------------------------
    |
    | How many live turns one chat thread may hold at once: one producing plus
    | `depth - 1` queued behind it. A send past the depth is the only case that
    | still hands the draft back ("send this again in a moment") — inside it, a
    | second ask is persisted and queued, and TurnAdmission's per-conversation
    | slot is what keeps the thread's turns strictly one-at-a-time so two
    | answers never interleave in the same transcript.
    |
    | This is deliberately NOT `admission.per_agent_interactive`: that governs
    | how many threads an agent may answer CONCURRENTLY (2), this governs how
    | deep ONE thread may queue. Collapsing them into one number would tie a
    | fairness knob to a UI affordance.
    |
    */

    'chat' => [
        'max_live_turns_per_thread' => max(1, (int) env('AGENTS_CHAT_THREAD_QUEUE_DEPTH', 2)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat Files On Object Storage (ADR-0024 §23)
    |--------------------------------------------------------------------------
    |
    | The laravel cohort stores chat uploads + agent-produced downloads on a
    | filesystem disk instead of SSHing them to a VM. `disk` is any configured
    | filesystem (local in dev, an object-storage bucket in prod — provisioned
    | in ENG-578). Inbound + generated files are pruned at `retention_days`;
    | download links are short-lived signed routes (`signed_url_ttl_minutes`).
    |
    */

    'files' => [
        'disk' => env('AGENTS_FILES_DISK', env('FILESYSTEM_DISK', 'local')),
        'inbound_prefix' => 'inbound',
        'outbound_prefix' => 'outbound',
        'retention_days' => (int) env('AGENTS_FILES_RETENTION_DAYS', 90),
        'signed_url_ttl_minutes' => (int) env('AGENTS_FILES_SIGNED_URL_TTL_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Open-Web Tools (ADR-0024 §39)
    |--------------------------------------------------------------------------
    |
    | The in-process successors of the VM's web_fetch/web_search built-ins
    | (Brave the default search backend). `fetch_budget` is the combined
    | open-web fetch cap per turn (TOOLS.md governance — internal/platform hosts
    | don't count). `denylist` routes platform/storefront/search-engine hosts to
    | the right platform tool instead, preserving the VM refusal messages.
    |
    */

    'web' => [
        'fetch_budget' => (int) env('AGENTS_WEB_FETCH_BUDGET', 8),
        'search_budget' => (int) env('AGENTS_WEB_SEARCH_BUDGET', 5),
        'fetch_timeout_seconds' => (int) env('AGENTS_WEB_FETCH_TIMEOUT', 15),
        'text_cap' => (int) env('AGENTS_WEB_TEXT_CAP', 20000),

        // Sent on every web_fetch. Identify yourself honestly and give operators a
        // way to reach you — a nameless agent crawler gets blocked, and the block
        // arrives as thin extractions rather than as an error.
        'user_agent' => env('AGENTS_WEB_USER_AGENT', 'LaravelAgentKernel/1.0 (+https://example.com/bot)'),

        // Which web_search backend to use: 'brave' or 'gemini'. Brave honors
        // freshness/date/count natively and needs no LLM round-trip, so it is the
        // default; Gemini (Google Search grounding) is the fallback and handles
        // those filters only best-effort, by folding them into the query as search
        // operators. An unrecognized value resolves to Gemini. Read by
        // AppServiceProvider's WebSearchProvider bind.
        'search_provider' => env('AGENTS_WEB_SEARCH_PROVIDER', 'brave'),
        'brave' => [
            'key' => env('BRAVE_SEARCH_KEY'),
            'endpoint' => env('BRAVE_SEARCH_ENDPOINT', 'https://api.search.brave.com/res/v1/web/search'),
        ],

        'gemini' => [
            'key' => env('WEB_SEARCH_API_KEY', env('GEMINI_API_KEY')),
            'model' => env('WEB_SEARCH_GEMINI_MODEL', 'gemini-2.5-flash'),
            'endpoint' => env('WEB_SEARCH_GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta'),
        ],

        // Hosts web_fetch refuses, each with the message the agent is given instead.
        // Two jobs: steer the agent to a purpose-built tool where one exists, and
        // stop it scraping search-engine HTML (which returns markup that parses to
        // nothing useful and gets you rate-limited).
        //
        // The MESSAGE is the important half — a bare refusal makes the agent retry
        // the same URL, while naming the alternative makes it switch. Add your own
        // hosts here as you add tools that own them.
        'denylist' => [
            ['suffix' => 'bing.com', 'message' => 'Do not scrape search-engine HTML — use the web_search tool, then fetch a specific result URL.'],
            ['suffix' => 'google.com', 'message' => 'Do not scrape search-engine HTML — use the web_search tool, then fetch a specific result URL.'],
            ['suffix' => 'duckduckgo.com', 'message' => 'Do not scrape search-engine HTML — use the web_search tool, then fetch a specific result URL.'],
        ],
    ],

];
