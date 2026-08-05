<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ActivateAfterPaymentAction;
use App\Enums\EmployeeStatus;
use App\Exceptions\LiteLlmKeyException;
use App\Http\Requests\StoreAiEmployeeRequest;
use App\Http\Requests\UpdateAiEmployeeRequest;
use App\Http\Requests\UpdateCronJobRequest;
use App\Http\Resources\AiEmployeeResource;
use App\Http\Resources\BlueprintResource;
use App\Jobs\DestroyEmployee;
use App\Jobs\ProvisionEmployee;
use App\Models\AiEmployee;
use App\Models\Blueprint;
use App\Models\CronJob;
use App\Models\User;
use App\Services\AgentTools\SimpleFrequencySchedule;
use App\Services\BillingService;
use App\Services\EmployeeAutoProvisionService;
use App\Services\LiteLlmKeyService;
use App\Support\SelectableModels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

final class AiEmployeeController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('throttle:5,1', only: ['store']),
            new Middleware('throttle:10,1', only: ['update']),
            new Middleware('throttle:3,1', only: ['destroy']),
        ];
    }

    public function __construct(
        private readonly BillingService $billing,
        private readonly EmployeeAutoProvisionService $autoProvisionService,
        private readonly LiteLlmKeyService $keys,
    ) {}

    /**
     * Re-assert this agent's key model allowlist after its model changed (ENG-938).
     *
     * 🔑 A per-agent key's `models` list is a SNAPSHOT taken at `/key/generate`, so
     * any id added to `services.litellm.default_models` afterwards is 403'd by every
     * key minted before it — while the row insists the agent is on that model. The
     * seat (`litellm/gpt-5.4-seat`) is exactly such an id, and it is selectable here
     * by admins, so both model-write paths in this controller have to close the gap.
     *
     * ⚠️ Swallowed rather than fatal, and that is a considered trade: the model
     * change is already saved by the time we get here, so throwing would 500 a
     * request whose work succeeded. The loud path is {@see \App\Console\Commands\SeatOptIn},
     * which syncs the key BEFORE writing the row and refuses to proceed if it fails.
     * Here the failure is logged with everything needed to re-run it by hand — and
     * it is not silent in the way that matters, because the very next call on the
     * unpermitted model returns a 403 the operator will see.
     */
    private function syncKeyAllowlist(AiEmployee $employee): void
    {
        try {
            $this->keys->syncModels($employee);
        } catch (LiteLlmKeyException $e) {
            Log::warning('litellm_key_allowlist_sync_failed', [
                'employee_id' => $employee->id,
                'model' => $employee->model,
                'error' => $e->getMessage(),
                'remedy' => 'php artisan seat:opt-in '.$employee->id,
            ]);
        }
    }

    /**
     * There is no all-agents grid in the agent-first dashboard: /employees
     * resolves straight to an agent's default section (Chat). On first
     * visit it auto-provisions one; with none at all it falls back to Create.
     */
    public function index(Request $request): RedirectResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        // First-run landing (ADR-0018): a user who hasn't seen the Dashboard tour
        // lands on Output, where the first plan is being produced and the tour
        // auto-starts. Once seen (Skip/Finish stamps the flag) they land on Chat.
        $landing = $user->dashboard_tour_seen_at === null ? 'employees.home' : 'employees.chat';

        // Auto-provision a default employee on the user's first visit to the dashboard
        $autoProvisioned = $this->autoProvisionService->provision($user);
        if ($autoProvisioned) {
            return redirect()->route($landing, $autoProvisioned)
                ->with('success', 'Your first AI Employee is being set up!');
        }

        $first = $user->aiEmployees()->latest()->first();
        if ($first !== null) {
            return redirect()->route($landing, $first);
        }

        return redirect()->route('employees.create');
    }

    public function create(Request $request): Response
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $resolveBlueprints = static fn () => Blueprint::all();
        $blueprints = Cache::remember('blueprints_all', now()->addHours(1), $resolveBlueprints);
        if ($blueprints->isEmpty() && Blueprint::query()->exists()) {
            Cache::forget('blueprints_all');
            $blueprints = Cache::remember('blueprints_all', now()->addHours(1), $resolveBlueprints);
        }

        $providers = $user->availableProviders();
        $billingOverview = $this->billing->getBillingOverview($user);

        return Inertia::render('Employees/Create', [
            'blueprints' => BlueprintResource::collection($blueprints)->resolve(),
            'priceDisplay' => $this->billing->currentPlanDetails($user)['display_price'] ?? null,
            'availableProviders' => $providers,
            'availableModels' => $this->filterModelsForUser($user),
            'billingOverview' => $billingOverview,
        ]);
    }

    public function store(StoreAiEmployeeRequest $request): RedirectResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $validated = $request->validated();
        $validated['model'] = $validated['model'] ?? (string) config('agents.default_model');

        /** @var \App\Models\AiEmployee $employee */
        $employee = $user->aiEmployees()->create([
            ...$validated,
            'status' => EmployeeStatus::PROVISIONING,
            'is_internal' => (bool) $user->is_admin,
            'is_billable' => false,
        ]);
        $employee->activityLogs()->create([
            'type' => 'created',
            'message' => "AI Employee \"{$employee->name}\" was created. Provisioning now.",
        ]);

        ProvisionEmployee::dispatch($employee);

        return redirect()->route('employees.usage', $employee)
            ->with('success', 'AI Employee created! Provisioning started automatically.');
    }

    /**
     * The bare employee URL (/employees/{id}) has no page of its own; it
     * resolves to the agent's default section (Chat). The former Usage view now
     * lives at its own URL (employees.usage).
     */
    public function show(Request $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('view', $employee);

        return redirect()->route('employees.chat', $employee);
    }

    /**
     * The standalone Usage page merged into Billing (Settings → Billing &
     * usage). The route stays: it still runs the post-checkout activation
     * side effect (?activated=1) before landing on the merged page.
     */
    public function usage(Request $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('view', $employee);

        // Auto-provision employee if returning from successful checkout (idempotent — only from pending_payment/draft)
        if ($request->query('activated')) {
            app(ActivateAfterPaymentAction::class)->execute($employee);
        }

        return redirect()->route('billing.index', ['employee' => $employee->id]);
    }

    /**
     * Scheduled jobs (cron) for an agent — its own sidebar section in the
     * agent-first dashboard. Mirrors the cron payload that used to live on the
     * Overview/Usage page.
     */
    public function jobs(Request $request, AiEmployee $employee): Response
    {
        $this->authorize('view', $employee);

        // Stable registration order, so pausing/editing a job never reshuffles the list.
        $employee->load([
            'cronJobs' => fn ($q) => $q->orderBy('created_at')->orderBy('id'),
        ]);

        return Inertia::render('Employees/Jobs', [
            'employee' => (new AiEmployeeResource($employee))->resolve(),
            'cronJobs' => $employee->cronJobs->map(function ($j) {
                $presentation = \App\Support\AutomationPresenter::describe($j->name);

                return [
                    'id' => $j->id,
                    'name' => $j->name,
                    // Friendly presentation for the Automations page (see AutomationPresenter).
                    'title' => $presentation['title'],
                    'description' => $presentation['description'],
                    'group' => $presentation['group'],
                    'schedule_kind' => $j->schedule_kind,
                    'schedule_expr' => $j->schedule_expr,
                    'schedule_tz' => $j->schedule_tz,
                    'enabled' => $j->enabled,
                    'is_customized' => $j->isCustomized(),
                    'next_run_at' => $j->next_run_at?->toIso8601String(),
                    'pending_action' => $j->pending_action,
                    'sync_error' => $j->sync_error,
                ];
            })->values(),
        ]);
    }

    /**
     * Edit a scheduled job's schedule from the dashboard. The CronJob row IS the
     * schedule, so the change applies synchronously in-process and takes effect
     * immediately.
     */
    public function updateJob(UpdateCronJobRequest $request, AiEmployee $employee, CronJob $job): RedirectResponse
    {
        $this->guardJob($employee, $job);

        // Simple variant (the Research/Concepts Frequency button): a preset is
        // all the client sends — the concrete schedule is derived from the job.
        // Save persists the cadence ONLY; pausing/resuming is a separate control
        // (enable/disable), so a paused job stays paused across a cadence change.
        // Applies instantly in-process.
        if ($request->isSimple()) {
            $params = SimpleFrequencySchedule::params($job, (string) $request->input('frequency'));
            app(\App\Services\AgentTools\CronTool::class)
                ->execute($employee, 'edit', ['id' => $job->id] + $params, []);
            $this->clearStalePending($job);

            return back()->with('success', 'Frequency updated');
        }

        return $this->queueCronAction($job, 'edit', $request->toCronParams($job->id), 'Updating schedule…');
    }

    public function enableJob(AiEmployee $employee, CronJob $job): RedirectResponse
    {
        $this->guardJob($employee, $job);

        return $this->queueCronAction($job, 'enable', ['id' => $job->id], 'Resuming job…');
    }

    public function disableJob(AiEmployee $employee, CronJob $job): RedirectResponse
    {
        $this->guardJob($employee, $job);

        return $this->queueCronAction($job, 'disable', ['id' => $job->id], 'Pausing job…');
    }

    public function resetJob(AiEmployee $employee, CronJob $job): RedirectResponse
    {
        $this->guardJob($employee, $job);
        abort_unless($job->isCustomized(), 422, 'This job schedule has not been customized.');

        return $this->queueCronAction($job, 'reset', ['id' => $job->id], 'Restoring default schedule…');
    }

    /**
     * Shared precondition for the cron mutation endpoints: owner-only, the job must
     * belong to this employee, and the agent must be online. Changes now apply
     * synchronously in-process (no `pending_action` in-flight state to gate on).
     */
    private function guardJob(AiEmployee $employee, CronJob $job): void
    {
        $this->authorize('update', $employee);
        abort_unless($job->ai_employee_id === $employee->id, 404);
        abort_unless(
            $employee->isOnline(),
            422,
            'This agent is offline — start it before changing its scheduled jobs.',
        );
    }

    /**
     * Apply a cron mutation in-process (ENG-616): the CronJob row IS the schedule,
     * so the change takes effect immediately — no SSH, no pending_action to poll on.
     *
     * @param  array<string, mixed>  $params
     */
    private function queueCronAction(CronJob $job, string $action, array $params, string $message): RedirectResponse
    {
        $employee = $job->aiEmployee;
        abort_if($employee === null, 404);

        app(\App\Services\AgentTools\CronTool::class)->execute($employee, $action, $params, []);
        $this->clearStalePending($job);

        return back()->with('success', $message);
    }

    /**
     * Clear any leftover in-flight markers from the retired SSH flow. In-process
     * applies never set these, so a non-null value is stale — drop it so the row
     * doesn't stay locked in the UI's "applying…" state.
     */
    private function clearStalePending(CronJob $job): void
    {
        if ($job->pending_action !== null || $job->sync_error !== null) {
            $job->forceFill(['pending_action' => null, 'sync_error' => null])->save();
        }
    }

    public function edit(Request $request, AiEmployee $employee): Response
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $this->authorize('update', $employee);

        $blueprints = Cache::remember('blueprints_all', now()->addHours(1), function () {
            return Blueprint::all();
        });

        return Inertia::render('Employees/Edit', [
            'employee' => (new AiEmployeeResource($employee))->resolve(),
            'blueprints' => BlueprintResource::collection($blueprints)->resolve(),
            'availableModels' => $this->filterModelsForUser($user),
        ]);
    }

    public function update(UpdateAiEmployeeRequest $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('update', $employee);

        $validated = $request->validated();
        $oldModel = $employee->model;

        $employee->update($validated);

        $modelChanged = ($validated['model'] ?? null) !== $oldModel;

        // A per-agent key's model allowlist is a snapshot taken when the key was
        // minted, so an id added to `default_models` afterwards is 403'd by every
        // existing key — while this row happily claims to be on it (ENG-938). The
        // admin picker can select the seat, so it has to close that gap too, not
        // just `seat:opt-in`. Idempotent, and only on an actual model change.
        if ($modelChanged) {
            $this->syncKeyAllowlist($employee);
        }

        if ($modelChanged && $employee->status === EmployeeStatus::ONLINE) {
            // The model lives in ai_employees.model (saved above) and the next
            // turn resolves it (ENG-591) — nothing to push, just record it.
            $employee->activityLogs()->create([
                'type' => 'model_switched',
                'message' => "Model is now {$employee->model}.",
            ]);
            $flash = 'Model updated — the next turn will use it.';
        } else {
            $employee->activityLogs()->create([
                'type' => 'config_changed',
                'message' => "Configuration updated for \"{$employee->name}\".",
            ]);
            $flash = 'AI Employee updated successfully.';
        }

        return redirect()->route('employees.show', $employee)
            ->with('success', $flash);
    }

    public function destroy(Request $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('delete', $employee);

        $name = $employee->name;

        DestroyEmployee::dispatch($employee);
        $employee->update(['status' => EmployeeStatus::TERMINATING]);

        return redirect()->route('employees.index')
            ->with('success', "AI Employee \"{$name}\" is being deleted. Server and subscription will be cleaned up.");
    }

    /**
     * Render the Model configuration page: primary model picker + per-model
     * thinking level + agent-wide reasoning visibility.
     */
    public function editModelConfig(Request $request, AiEmployee $employee): Response
    {
        $this->authorize('update', $employee);

        /** @var \App\Models\User $user */
        $user = $request->user();

        return Inertia::render('Employees/ModelConfiguration', [
            'employee' => (new AiEmployeeResource($employee))->resolve(),
            'availableModels' => $this->filterModelsForUser($user),
            'thinkingLevels' => AiEmployee::THINKING_LEVELS,
            'visibilityModes' => AiEmployee::REASONING_VISIBILITY,
            'currentConfig' => [
                'model' => $employee->model,
                'model_thinking' => $employee->modelThinking(),
                'reasoning_visibility' => $employee->reasoningVisibility(),
                'final_message_only' => $employee->finalMessageOnly(),
            ],
        ]);
    }

    /**
     * Persist the Model configuration form.
     *
     * Validates each piece independently and dispatches the right runtime job
     * only for the parts that actually changed — to avoid an unnecessary
     * gateway restart when the user only flipped the model.
     */
    public function updateModelConfig(Request $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('update', $employee);

        $supportedModels = collect((array) config('services.litellm.default_models'))
            ->map(fn (string $id) => 'litellm/'.$id)
            ->all();

        $validated = $request->validate([
            'model' => ['required', 'string', 'in:'.implode(',', $supportedModels)],
            'model_thinking' => ['required', 'array'],
            'model_thinking.*' => ['required', 'string', 'in:'.implode(',', AiEmployee::THINKING_LEVELS)],
            'reasoning_visibility' => ['required', 'string', 'in:'.implode(',', AiEmployee::REASONING_VISIBILITY)],
            'final_message_only' => ['required', 'boolean'],
        ]);

        $oldModel = $employee->model;
        $oldThinking = $employee->modelThinking();
        $oldVisibility = $employee->reasoningVisibility();
        $oldFinalOnly = $employee->finalMessageOnly();

        // Normalise the thinking map: drop any keys that aren't a supported model,
        // and fill in defaults for any supported model the form didn't submit.
        $thinking = [];
        foreach ($supportedModels as $modelId) {
            $thinking[$modelId] = $validated['model_thinking'][$modelId] ?? AiEmployee::DEFAULT_THINKING_LEVEL;
        }

        $employee->forceFill([
            'model' => $validated['model'],
            'config' => array_merge((array) $employee->config, [
                'model_thinking' => $thinking,
                'reasoning_visibility' => $validated['reasoning_visibility'],
                'final_message_only' => $validated['final_message_only'],
            ]),
        ])->save();

        $modelChanged = $validated['model'] !== $oldModel;

        // Second model-write path, same reason as update() — see syncKeyAllowlist().
        if ($modelChanged) {
            $this->syncKeyAllowlist($employee);
        }

        $thinkingChanged = $thinking !== $oldThinking;
        $visibilityChanged = $validated['reasoning_visibility'] !== $oldVisibility;
        $finalOnlyChanged = $validated['final_message_only'] !== $oldFinalOnly;

        $online = $employee->status === EmployeeStatus::ONLINE;

        // Model + thinking config live in ai_employees (saved above) and are read
        // by the next turn (ENG-591) — there is no running process to push to, so
        // we just record the change.
        if ($modelChanged && $online) {
            $employee->activityLogs()->create([
                'type' => 'model_switched',
                'message' => "Model is now {$employee->model}.",
            ]);
        }

        if (($thinkingChanged || $visibilityChanged || $finalOnlyChanged) && $online) {
            $employee->activityLogs()->create([
                'type' => 'thinking_config_applied',
                'message' => 'Thinking levels + reasoning visibility saved — the next turn will use them.',
            ]);
        }

        if (! $modelChanged && ! $thinkingChanged && ! $visibilityChanged && ! $finalOnlyChanged) {
            // No-op save (defensive flash so the user gets feedback either way).
            $flash = 'No changes to apply.';
        } elseif ($online) {
            $flash = 'Changes saved — the next turn will use them.';
        } else {
            $flash = 'Saved. Changes will apply on the next provisioning.';
        }

        return redirect()->route('employees.model-config.edit', $employee)
            ->with('success', $flash);
    }

    /**
     * Filter available models based on user's API keys + built-in providers.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * ENG-890: the platform runs on one pinned model, so a customer is offered
     * exactly that one and an admin still sees the full list (the escape hatch
     * for moving an agent off the seat when it throttles).
     *
     * The logic lives in {@see SelectableModels} rather than here because both
     * FormRequests must validate against the SAME list — narrowing the page
     * without narrowing the validator, or the reverse, is how the two drift.
     *
     * The old per-provider filtering below this was already dead: it only ran
     * when `services.litellm.master_key` was unset, which no environment does,
     * and it keyed on native provider keys that the LiteLLM migration retired.
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterModelsForUser(User $user): array
    {
        return SelectableModels::forUser($user);
    }
}
