<?php

declare(strict_types=1);

namespace App\Providers;

use App\Logging\JobLogContextSubscriber;
use App\Models\AiEmployee;
use App\Models\ApiKey;
use App\Models\Integration;
use App\Observers\IntegrationObserver;
use App\Policies\AiEmployeePolicy;
use App\Policies\ApiKeyPolicy;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected array $policies = [
        AiEmployee::class => AiEmployeePolicy::class,
        ApiKey::class => ApiKeyPolicy::class,
    ];

    public function register(): void
    {
        // One registry of integration tools per process — the ctor registers
        // everything in config('tools.registered'), and runtime register() calls
        // must stick for every consumer.
        $this->app->singleton(\App\Services\AgentTools\AgentToolService::class);

        // ADR-0024 §45: the chat-turn producer seam. Scoped, so within one
        // request/job the producer is a single instance and AgentTurnJob can read
        // the side-effect tracker of the turn it just ran (ADR §4 retry policy).
        $this->app->scoped(
            \App\Contracts\AgentTurnProducer::class,
            \App\Services\Agent\AgentTurnRunner::class,
        );

        // ADR-0024 §6: one wall-clock per turn, shared with nested subtasks.
        $this->app->scoped(\App\Services\Agent\TurnClock::class);
        // Per-turn open-web budgets (ADR-0024 §39): one counter per request/job,
        // reset by the runner at turn start.
        $this->app->scoped(\App\Services\AgentRuntime\WebFetchBudget::class);
        $this->app->scoped(\App\Services\AgentRuntime\WebSearchBudget::class);
        $this->app->singleton(\App\Services\AgentRuntime\SsrfGuard::class);

        // Web search backend (ADR-0024 §39), selected by agents.web.search_provider.
        // Brave honors freshness/date/count natively and is a direct search API — no
        // LLM round-trip — but needs BRAVE_SEARCH_KEY. Gemini (Google Search
        // grounding on GEMINI_API_KEY) is the default and the fallback for an
        // unrecognized value.
        $this->app->bind(
            \App\Services\AgentRuntime\Contracts\WebSearchProvider::class,
            fn (): \App\Services\AgentRuntime\Contracts\WebSearchProvider => match (config('agents.web.search_provider')) {
                'brave' => new \App\Services\AgentRuntime\BraveSearchProvider,
                default => new \App\Services\AgentRuntime\GeminiSearchProvider,
            },
        );

        // Request-scoped tool-usage accumulator: metered tool clients push usage
        // here, AgentToolService drains it per call. Singleton + reset-per-call is
        // safe under FPM and Octane alike.
        $this->app->singleton(\App\Services\Billing\ToolUsageSink::class);

        // Per-turn billing seam. The default records usage and charges nothing;
        // bind your own TurnBiller to meter or bill a turn. See the contract.
        $this->app->bind(
            \App\Contracts\TurnBiller::class,
            \App\Services\Billing\RecordingTurnBiller::class,
        );
    }

    public function boot(): void
    {
        $this->registerPolicies();

        Event::subscribe(JobLogContextSubscriber::class);

        // ADR-0041 §D: one global job-failure sink — tier-severity logging on top
        // of Laravel's failed_jobs dead-letter, for all jobs at once.
        Event::listen(
            \Illuminate\Queue\Events\JobFailed::class,
            [\App\Queue\Listeners\ReliabilityFailureListener::class, 'handle'],
        );

        // ADR-0041 §D: and one global gate that ENFORCES the retry-composition
        // rule (transient AND idempotent) for every profiled job. Without it the
        // rule is decorative and Laravel just honours each job's raw $tries — see
        // ReliabilityRetryGate. Bus pipes wrap queued execution, so this is the
        // single registration point.
        Bus::pipeThrough([\App\Queue\ReliabilityRetryGate::class]);

        // Responses-API driver that streams gpt-5.x reasoning summaries as
        // thinking (ADR-0024 §22/§24). Registered as a laravel/ai custom driver
        // so LlmProviderFactory can select it per model family; see
        // OpenAiReasoningGateway for why the bundled deepseek/openai drivers
        // can't surface OpenAI reasoning.
        $this->app->make(\Laravel\Ai\AiManager::class)->extend(
            'openai-reasoning',
            fn ($app, array $config): \Laravel\Ai\Providers\OpenAiProvider => new \Laravel\Ai\Providers\OpenAiProvider(
                new \App\Services\AgentRuntime\Providers\OpenAiReasoningGateway($app['events']),
                $config,
                $app->make(\Illuminate\Contracts\Events\Dispatcher::class),
            ),
        );

        Integration::observe(IntegrationObserver::class);
    }

    /**
     * Register the application's policies.
     */
    protected function registerPolicies(): void
    {
        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }
    }
}
