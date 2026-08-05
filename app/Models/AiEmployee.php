<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EmployeeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $blueprint_id
 * @property string $name
 * @property EmployeeStatus $status
 * @property bool $is_internal
 * @property bool $is_billable
 * @property string $model
 * @property int|null $server_id
 * @property string|null $cloud_instance_id
 * @property string|null $last_session_id
 * @property \Illuminate\Support\Carbon|null $last_session_id_at
 * @property \Illuminate\Support\Carbon|null $last_health_report_at
 * @property string|null $health_status
 * @property array<string, mixed>|null $last_health_payload
 * @property string|null $cloud_provider
 * @property string|null $ip_address
 * @property string|null $tailscale_ip
 * @property string|null $gateway_url
 *                                    * @property string|null $instance_token_hash
 * @property string|null $litellm_key
 * @property string|null $litellm_key_alias
 * @property \Illuminate\Support\Carbon|null $litellm_key_minted_at
 * @property \Illuminate\Support\Carbon|null $vm_retained_until
 * @property array<string, mixed>|null $config
 * @property array<string, mixed>|null $brand_design
 * @property array<string, mixed>|null $channels
 * @property array<string, mixed>|null $permissions
 * @property array<string, string>|null $workspace_files
 * @property string|null $provisioned_content_version
 * @property array<string, string>|null $provisioned_placeholder_map
 * @property \Illuminate\Support\Carbon|null $last_gateway_restart_at
 * @property \Illuminate\Support\Carbon|null $last_health_check
 * @property int $health_failures
 * @property \Illuminate\Support\Carbon|null $runtime_suspended_at
 * @property string|null $runtime_suspend_reason
 * @property \Illuminate\Support\Carbon|null $onboarding_kb_seeded_at
 * @property \Illuminate\Support\Carbon|null $onboarding_crons_registered_at
 * @property \Illuminate\Support\Carbon|null $first_research_ran_at
 * @property \Illuminate\Support\Carbon|null $first_research_converged_at
 * @property \Illuminate\Support\Carbon|null $competitor_scan_started_early_at
 * @property \Illuminate\Support\Carbon|null $early_competitor_scan_settled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read Blueprint|null $blueprint
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ActivityLog> $activityLogs
 */
class AiEmployee extends Model
{
    /** @use HasFactory<\Database\Factories\AiEmployeeFactory> */
    use HasFactory, HasUuids;

    /**
     * New agents join the central KB cohort (ADR-0012 §5) regardless of which
     * creation path mints them. `runtime` is NOT defaulted here — it is filled
     * from `agents.provisioning.default_runtime` in the `saving` hook so every
     * creation path (auto-provision, manual create, Slack, post-payment) honours
     * AGENTS_DEFAULT_RUNTIME, not just the auto-provision service.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kb_store' => 'central',
    ];

    protected $fillable = [
        'user_id',
        'blueprint_id',
        'name',
        'status',
        'is_internal',
        'is_billable',
        'model',
        'server_id',
        'cloud_instance_id',
        'last_session_id',
        'last_session_id_at',
        'user_messages_count',
        'last_health_report_at',
        'health_status',
        'last_health_payload',
        'cloud_provider',
        'ip_address',
        'tailscale_ip',
        'gateway_url',
        'gateway_auth_token',
        'instance_token_hash',
        'kb_store',
        'runtime',
        'vm_retained_until',
        'litellm_key',
        'litellm_key_alias',
        'litellm_key_minted_at',
        'config',
        'brand_design',
        'channels',
        'permissions',
        'workspace_files',
        'provisioned_content_version',
        'provisioned_placeholder_map',
        'last_gateway_restart_at',
        'last_health_check',
        'health_failures',
        'runtime_suspended_at',
        'runtime_suspend_reason',
        'onboarding_kb_seeded_at',
        'onboarding_crons_registered_at',
        'first_research_ran_at',
        'first_research_converged_at',
        'competitor_scan_started_early_at',
        'early_competitor_scan_settled_at',
        'todo_creators_done_at',
        'todo_concepts_seen_at',
        'todo_ads_done_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => EmployeeStatus::class,
            'config' => 'array',
            'brand_design' => 'array',
            'channels' => 'array',
            'permissions' => 'array',
            'workspace_files' => 'array',
            'provisioned_placeholder_map' => 'array',
            'last_gateway_restart_at' => 'datetime',
            'is_internal' => 'boolean',
            'is_billable' => 'boolean',
            'last_health_check' => 'datetime',
            'last_session_id_at' => 'datetime',
            'user_messages_count' => 'integer',
            'last_health_report_at' => 'datetime',
            'last_health_payload' => 'array',
            'health_failures' => 'integer',
            'runtime_suspended_at' => 'datetime',
            'onboarding_kb_seeded_at' => 'datetime',
            'onboarding_crons_registered_at' => 'datetime',
            'first_research_ran_at' => 'datetime',
            'first_research_converged_at' => 'datetime',
            'competitor_scan_started_early_at' => 'datetime',
            'early_competitor_scan_settled_at' => 'datetime',
            'todo_creators_done_at' => 'datetime',
            'todo_concepts_seen_at' => 'datetime',
            'todo_ads_done_at' => 'datetime',
            'litellm_key' => 'encrypted',
            'litellm_key_minted_at' => 'datetime',
            'vm_retained_until' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // ADR-0024 §33 invariant: the Laravel runtime has no VM to keep a KB
        // on, so runtime=laravel requires the central store. Enforced at save
        // time so no code path (console, jobs, admin) can create a laravel-
        // runtime employee that would silently read an empty KB.
        static::saving(function (self $employee): void {
            // ADR-0024 §33: laravel is the only runtime now (the VM cohort is
            // retired), so a creation path that didn't set one gets laravel.
            // Runs before the validation below, and only on insert, so an
            // explicit runtime always wins and updates never re-cohort a row.
            if (! $employee->exists && blank($employee->runtime)) {
                $employee->runtime = self::RUNTIME_LARAVEL;
            }

            if (! in_array($employee->runtime, self::RUNTIMES, true)) {
                throw new \LogicException(
                    "Invalid ai_employees.runtime [{$employee->runtime}] — expected one of: ".implode(', ', self::RUNTIMES).'.',
                );
            }

            // The VM runtime is retired (ENG-714): the in-process laravel runtime
            // is the only path. The column stays so existing rows read back, but
            // no code may create or re-save a `vm` row — a surviving one fails
            // loudly here rather than silently flowing into laravel-only paths.
            if ($employee->runtime === self::RUNTIME_VM) {
                throw new \LogicException(
                    "The VM runtime is retired (ENG-714); employee [{$employee->id}] cannot be saved with runtime=vm.",
                );
            }

            if (! $employee->usesCentralKb()) {
                throw new \LogicException(
                    'runtime=laravel requires kb_store=central (ADR-0024 §33) — '
                    ."employee [{$employee->id}] has kb_store [{$employee->kb_store}].",
                );
            }
        });

        // agent_documents now lives on the primary DB with an FK cascade
        // (ADR-0027), so employee deletion cascades to it automatically — no
        // cross-connection cleanup hook needed.
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Blueprint, $this> */
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(Blueprint::class);
    }

    /** @return HasMany<ActivityLog, $this> */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /** @return HasMany<ChatMessage, $this> */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /** @return HasMany<ChatMessageFeedback, $this> */
    public function chatMessageFeedback(): HasMany
    {
        return $this->hasMany(ChatMessageFeedback::class);
    }

    /**
     * The agent's whole-file markdown KB documents (ADR-0024 §19) — its long-term
     * memory. Every knowledge-base query goes through this relation, so it is
     * tenant-scoped by construction; see {@see \App\Services\AgentKb\KbStore}.
     *
     * @return HasMany<AgentDocument, $this>
     */
    public function agentDocuments(): HasMany
    {
        return $this->hasMany(AgentDocument::class, 'employee_id');
    }

    /**
     * The brand's own products (ENG-965) — typed, owner-authored rows, ordered
     * for display. Distinct from `agent_records` of kind `product`, which is
     * research about a competitor's catalog.
     *
     * @return HasMany<BrandProduct, $this>
     */
    public function brandProducts(): HasMany
    {
        return $this->hasMany(BrandProduct::class, 'employee_id');
    }

    /**
     * The brand's customer personas (ENG-966) — typed rows whose `slug` survives
     * a rename, which is what angles reference.
     *
     * @return HasMany<BrandPersona, $this>
     */
    public function brandPersonas(): HasMany
    {
        return $this->hasMany(BrandPersona::class, 'employee_id');
    }

    /**
     * Per-agent editable workspace files (ADR-0024 §16): soul / identity /
     * user / memory rows. NOT the legacy `workspace_files` JSON attribute
     * (VM provisioning manifest) — always call this as a method; the dynamic
     * property resolves to the attribute, not this relation.
     *
     * @return HasMany<EmployeeWorkspaceFile, $this>
     */
    public function workspaceFiles(): HasMany
    {
        return $this->hasMany(EmployeeWorkspaceFile::class, 'ai_employee_id');
    }

    /**
     * Whether this agent uses the central platform KB store (ADR-0012 §5).
     * Legacy agents (`vm`) keep their on-VM SQLite KB and ADR-0011 SSH reads.
     */
    public function usesCentralKb(): bool
    {
        return $this->kb_store === 'central';
    }

    /**
     * Whether this agent runs on the in-process Laravel runtime (ADR-0024 §33)
     * instead of its per-agent OpenClaw VM.
     */
    public function usesLaravelRuntime(): bool
    {
        return $this->runtime === self::RUNTIME_LARAVEL;
    }

    /**
     * Whether this agent still runs on its per-agent OpenClaw VM (the legacy
     * cohort). The inverse of {@see usesLaravelRuntime()} — kept explicit so
     * migration/retirement code reads by intent (ADR-0024 §33, §34).
     */
    public function usesVmRuntime(): bool
    {
        return $this->runtime === self::RUNTIME_VM;
    }

    /**
     * Whether full-fidelity observability capture is forced for this agent
     * (ENG-620) — `config.observability.debug`. On, every LLM call and tool run
     * stores full prompts/responses/payloads (bypassing the default sampling).
     */
    public function hasObservabilityDebug(): bool
    {
        return (bool) data_get($this->config, 'observability.debug', false);
    }

    /** @return HasMany<ChatConversation, $this> */
    public function chatConversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class);
    }

    /** @return HasMany<Integration, $this> */
    public function integrations(): HasMany
    {
        return $this->hasMany(Integration::class);
    }

    /** @return HasMany<CronJob, $this> */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    /** @return HasMany<EmployeeOnboardingStep, $this> */
    public function onboardingSteps(): HasMany
    {
        return $this->hasMany(EmployeeOnboardingStep::class);
    }

    /** @return HasOne<EmployeeLlmUsage, $this> */
    public function llmUsage(): HasOne
    {
        return $this->hasOne(EmployeeLlmUsage::class);
    }

    /** @return HasMany<LlmUsageSnapshot, $this> */
    public function llmUsageSnapshots(): HasMany
    {
        return $this->hasMany(LlmUsageSnapshot::class);
    }

    public static function findByInstanceToken(string $token): ?self
    {
        return self::where('instance_token_hash', hash('sha256', $token))->first();
    }

    public function isOnline(): bool
    {
        return $this->status === EmployeeStatus::ONLINE;
    }

    /** Runtime cohorts (ADR-0024 §33): per-agent OpenClaw VM vs in-process laravel/ai. */
    public const RUNTIME_VM = 'vm';

    public const RUNTIME_LARAVEL = 'laravel';

    public const RUNTIMES = [self::RUNTIME_VM, self::RUNTIME_LARAVEL];

    /** Valid thinking levels stored in config.model_thinking (UI: None/Low/Medium/High). */
    public const THINKING_LEVELS = ['none', 'low', 'medium', 'high'];

    /** Valid reasoning visibility stored in config.reasoning_visibility (UI: Off / On (Streaming)). */
    public const REASONING_VISIBILITY = ['off', 'streamed'];

    // 'medium', not 'low': gpt-5-class models via LiteLLM/Azure return an EMPTY
    // reasoning summary at 'low' effort (verified live 2026-07-02 — low→0 summary
    // deltas, medium→rich summary text), so with reasoning visibility on the chat
    // would show no thinking. 'medium' is the minimum effort that yields summary
    // text. Tunable per-agent per-model via /model-config.
    public const DEFAULT_THINKING_LEVEL = 'medium';

    // Reasoning is streamed to the dashboard chat by default. The gateway only
    // surfaces it when the model actually returns reasoning summary text (e.g.
    // Claude); models that don't (some gpt-5 routes via LiteLLM) are suppressed
    // by the webchat-events patch, so this never shows empty "Thinking" blocks.
    public const DEFAULT_REASONING_VISIBILITY = 'streamed';

    /**
     * Per-model thinking level map. Returns low for any model not yet
     * configured so the rest of the pipeline always has a concrete level.
     *
     * @return array<string, string>
     */
    public function modelThinking(): array
    {
        $configured = (array) (($this->config['model_thinking'] ?? []));
        $out = [];
        foreach ((array) config('services.litellm.default_models', []) as $id) {
            $key = 'litellm/'.$id;
            $level = $configured[$key] ?? self::DEFAULT_THINKING_LEVEL;
            if (! in_array($level, self::THINKING_LEVELS, true)) {
                $level = self::DEFAULT_THINKING_LEVEL;
            }
            $out[$key] = $level;
        }

        return $out;
    }

    /**
     * Reasoning visibility (off|streamed) — defaults to off.
     */
    public function reasoningVisibility(): string
    {
        $v = (string) ($this->config['reasoning_visibility'] ?? self::DEFAULT_REASONING_VISIBILITY);

        return in_array($v, self::REASONING_VISIBILITY, true) ? $v : self::DEFAULT_REASONING_VISIBILITY;
    }

    /** Final-message-only delivery defaults OFF, so interim progress posts too.
     *  The UI exposes the inverse, "Show interim messages", defaulting ON. */
    public const DEFAULT_FINAL_MESSAGE_ONLY = false;

    /**
     * Final-message-only delivery. When true, OpenClaw suppresses intermediate
     * block replies (the step-by-step narration / tool preambles the model
     * emits while working) so only the final answer is posted to chat.
     * Carried to the VM as the gateway env var FAM_FINAL_MESSAGE_ONLY (via a
     * systemd drop-in + env file), not an openclaw.json key — the strict config
     * schema, re-validated by the Slack channel at startup, rejects unknown keys.
     */
    public function finalMessageOnly(): bool
    {
        return (bool) ($this->config['final_message_only'] ?? self::DEFAULT_FINAL_MESSAGE_ONLY);
    }

    public function runtimeSuspended(): bool
    {
        return $this->runtime_suspended_at !== null;
    }

    /**
     * Get the IronClaw web gateway API URL (port 3000 by default).
     *
     * The gateway_url points to the webhook server (port 18789) for health
     * checks and Slack. The API (memory, admin, secrets) runs on a separate port.
     */
    public function apiUrl(): ?string
    {
        // The VM gateway API is a legacy-cohort concept — the laravel cohort has
        // no VM (ENG-623). Reaching here for it is a bug (a VM path that skipped
        // its cohort gate), so fail loudly rather than silently return null.
        if ($this->usesLaravelRuntime()) {
            throw new \LogicException("apiUrl() is a VM-cohort concept; employee {$this->id} runs the laravel runtime.");
        }

        if (! $this->ip_address) {
            return null;
        }

        return "http://{$this->ip_address}:18789";
    }

    /**
     * Scope to only online employees.
     */
    /** @param Builder<static> $query
     * @return Builder<static> */
    public function scopeOnline(Builder $query): Builder
    {
        return $query->where('status', EmployeeStatus::ONLINE);
    }

    /**
     * Scope to only offline employees.
     */
    /** @param Builder<static> $query
     * @return Builder<static> */
    public function scopeOffline(Builder $query): Builder
    {
        return $query->where('status', EmployeeStatus::OFFLINE);
    }

    /**
     * Scope to employees belonging to a specific user.
     */
    /** @param Builder<static> $query
     * @return Builder<static> */
    public function scopeForUser(Builder $query, string|User $userId): Builder
    {
        $id = $userId instanceof User ? $userId->id : $userId;

        return $query->where('user_id', $id);
    }
}
