<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\EmployeeStatus;
use App\Models\Integration;
use App\Models\User;
use App\Support\AdminAccess;
use App\Support\Analytics;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Lab404\Impersonate\Services\ImpersonateManager;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                // Only expose safe fields — never send password hash, stripe tokens, or settings to the frontend.
                // is_admin resolves through impersonation (AdminAccess), so an admin impersonating a regular
                // user keeps the Admin nav tab / admin sections — matching the EnsureIsAdmin middleware.
                'user' => ($u = $request->user()) ? [
                    ...$u->only(['id', 'name', 'email', 'brand_name', 'brand_url', 'dashboard_tour_seen_at']),
                    'is_admin' => AdminAccess::isAdmin($u),
                    // Single source of "who is in-house": the client uses this to
                    // keep team testing out of PostHog (see resources/js/posthog.js),
                    // so the @selzee.com rule lives only in Analytics::isInternalEmail.
                    'is_internal' => Analytics::isInternalEmail($u->email),
                ] : null,
                // Drives the global "you are impersonating X" banner. Null unless active.
                'impersonating' => fn () => $this->impersonationContext($request),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'magic_link_sent' => fn () => $request->session()->get('magic_link_sent'),
            ],
            // Shared so the dashboard sidebar agent-picker works on every page.
            'sidebar_employees' => fn () => $this->sidebarEmployees($request),
            // Per-kind deliverable counts for the sidebar nav badges (Concepts /
            // Ads / Social posts / Creators). Null for the legacy VM-KB cohort,
            // whose counts would cost an SSH round-trip per page load.
            'sidebar_counts' => fn () => $this->sidebarCounts($request),
            // The automation behind each sidebar row's Frequency option, keyed by
            // row (see FrequencyJobMap). Shared rather than a page prop because the
            // kebab that opens it lives in the sidebar, which renders everywhere.
            // Lazy, so only a page whose layout actually reads it pays the query.
            'frequency_jobs' => fn () => $this->frequencyJobs($request),
            // Sidebar "Get started" onboarding todo state for the current agent.
            // Null for the legacy VM-KB cohort (no cheap counts) — those just get
            // the footer buttons. Drives the checklist that replaces them.
            'onboarding_todo' => fn () => $this->onboardingTodo($request),
            'integration_errors' => fn () => $this->collectIntegrationErrors($request),
            'posthog_api_key' => Analytics::posthogApiKey(),
            'credits_config' => [
                'signup_bonus' => (int) config('credits.signup_bonus'),
                'integration_bonus' => (int) config('credits.integration_bonus'),
                'dollar_rate' => (float) config('credits.dollar_rate'),
            ],
            // Credit balance + this cycle's burn — lazily resolved so the queries
            // only run on pages that read it (the sidebar credits meter). Mirrors
            // the authoritative, expiry-aware figures the Billing page uses.
            'credits' => fn () => ($u = $request->user()) ? $this->creditsSummary($u) : null,
        ];
    }

    /**
     * Sidebar credits meter data: the spendable balance plus how much this
     * credit cycle has burned, so the layout can render "left vs used" without
     * a Billing-page visit. The used sum is scoped to the current cycle (same
     * maths as BillingController), falling back to lifetime when there's no
     * active subscription grant.
     *
     * @return array{spendable: int, used: int, monthly_grant: int}
     */
    private function creditsSummary(User $user): array
    {
        $credits = app(\App\Services\CreditService::class);
        $billing = app(\App\Services\BillingService::class);

        $debits = $user->creditTransactions()
            ->whereIn('type', \App\Services\CreditService::USAGE_DEBIT_TYPES);
        $periodStart = $billing->currentPeriodStart($user);
        if ($periodStart !== null) {
            $debits->where('created_at', '>=', $periodStart);
        }

        return [
            'spendable' => $credits->balance($user),
            'used' => abs((int) $debits->sum('amount')),
            'monthly_grant' => (int) ($billing->currentPlanDetails($user)['monthly_credits'] ?? 0),
            'subscribed' => $billing->currentPlan($user) !== null,
        ];
    }

    /**
     * Impersonation banner context: the original admin and the user now being
     * viewed. Returns null when no impersonation session is active.
     *
     * @return array{admin: array{id: string, name: string, email: string}, target: array{id: string, name: string, email: string}}|null
     */
    private function impersonationContext(Request $request): ?array
    {
        $manager = app(ImpersonateManager::class);

        if (! $manager->isImpersonating()) {
            return null;
        }

        $target = $request->user();
        $admin = User::find($manager->getImpersonatorId());

        if (! $target instanceof User || ! $admin instanceof User) {
            return null;
        }

        return [
            'admin' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email],
            'target' => ['id' => $target->id, 'name' => $target->name, 'email' => $target->email],
        ];
    }

    /**
     * The user's employees for the sidebar agent-picker. Excludes terminating
     * (gone) and draft/pending (not yet a real agent). Minimal columns only.
     *
     * @return list<array{id: string, name: string, status: string, model: ?string, health_status: ?string}>
     */
    private function sidebarEmployees(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return [];
        }

        return array_values(
            $user->aiEmployees()
                ->whereNotIn('status', [
                    EmployeeStatus::DRAFT->value,
                    EmployeeStatus::PENDING_PAYMENT->value,
                    EmployeeStatus::TERMINATING->value,
                ])
                ->orderByDesc('updated_at')
                ->get(['id', 'name', 'status', 'model', 'health_status'])
                ->map(fn (\App\Models\AiEmployee $e) => [
                    'id' => $e->id,
                    'name' => $e->name,
                    'status' => $e->status->value,
                    'model' => $e->model,
                    'health_status' => $e->health_status,
                ])
                ->all()
        );
    }

    /**
     * Deliverable counts for the current sidebar agent — the route's employee,
     * falling back to the picker's first agent (matching the layout's
     * currentAgentId resolution). The `ad` kind spans observed research captures
     * and our drafts; only origin=draft ads are deliverables (ENG-634), so the
     * badge matches the Ads page count. Null when the agent keeps its KB on the
     * VM (no cheap count) or the count read fails — the sidebar hides badges.
     *
     * @return array{concept: int, ad: int, "social-post": int, "sourced-creator": int}|null
     */
    private function sidebarCounts(Request $request): ?array
    {
        $user = $request->user();

        if (! $user) {
            return null;
        }

        $employee = $this->resolveSidebarEmployee($request);

        if (! $employee || ! $employee->usesCentralKb()) {
            return null;
        }

        try {
            $counts = $employee->agentRecords()
                ->whereIn('kind', ['concept', 'social-post', 'sourced-creator', 'insight'])
                ->selectRaw('kind, count(*) as c')
                ->groupBy('kind')
                ->pluck('c', 'kind');

            return [
                // The Analysis row's badge (ENG-971). Findings, not angles: the findings
                // are the free half of that surface (ADR-0011 §2), so the badge promises a
                // number the user can go and read. Archived findings are included — the
                // badge counts what the brand HOLDS, and the surface's own toggle is where
                // "live vs archived" is answered.
                'insight' => (int) ($counts['insight'] ?? 0),
                'concept' => (int) ($counts['concept'] ?? 0),
                'ad' => $employee->agentRecords()
                    ->where('kind', 'ad')
                    ->where('data->origin', 'draft')
                    ->count(),
                'social-post' => (int) ($counts['social-post'] ?? 0),
                'sourced-creator' => (int) ($counts['sourced-creator'] ?? 0),
            ];
        } catch (\Throwable) {
            return null; // agents store unavailable — badges just don't render
        }
    }

    /**
     * The automations each sidebar row's Frequency option edits, or null when
     * there is no agent to read them for. Null hides Frequency across the rail,
     * leaving Share as the only kebab item — the same shape Social posts always
     * has, so the menu degrades rather than showing a control that goes nowhere.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function frequencyJobs(Request $request): ?array
    {
        if (! $request->user()) {
            return null;
        }

        $employee = $this->resolveSidebarEmployee($request);
        if (! $employee) {
            return null;
        }

        try {
            return app(\App\Services\Automations\FrequencyJobMap::class)->for($employee);
        } catch (\Throwable) {
            return null;   // cron store unavailable — Frequency just doesn't render
        }
    }

    /**
     * The sidebar's current agent — the route's employee, else the picker's
     * first agent — matching the layout's `currentAgentId` resolution. Shared
     * by the badge counts and the "Get started" todo.
     */
    private function resolveSidebarEmployee(Request $request): ?\App\Models\AiEmployee
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $employee = $request->route('employee');
        if (is_string($employee)) {
            $employee = $user->aiEmployees()->find($employee);
        }
        if (! $employee instanceof \App\Models\AiEmployee || $employee->user_id !== $user->id) {
            $employee = $user->aiEmployees()
                ->whereNotIn('status', [
                    EmployeeStatus::DRAFT->value,
                    EmployeeStatus::PENDING_PAYMENT->value,
                    EmployeeStatus::TERMINATING->value,
                ])
                ->orderByDesc('updated_at')
                ->first();
        }

        return $employee instanceof \App\Models\AiEmployee ? $employee : null;
    }

    /**
     * Sidebar "Get started" todo state for the current agent. Null for the
     * legacy VM cohort (no cheap counts). When the user has permanently
     * dismissed it, only `dismissed` is returned — the item latches don't
     * matter and needn't be recomputed. Otherwise the three completion booleans
     * are returned; each reflects its visit latch (stamped when the user lands
     * on the item's page, see {@see \App\Onboarding\OnboardingTodo}).
     *
     * @return array{dismissed: bool, creators_done?: bool, concepts_done?: bool, ads_done?: bool}|null
     */
    private function onboardingTodo(Request $request): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $employee = $this->resolveSidebarEmployee($request);
        if (! $employee || ! $employee->usesCentralKb()) {
            return null;
        }

        if ($user->dashboard_todo_dismissed_at !== null) {
            return ['dismissed' => true];
        }

        try {
            return ['dismissed' => false, ...app(\App\Onboarding\OnboardingTodo::class)->itemsFor($employee)];
        } catch (\Throwable) {
            return null; // agents store unavailable — fall back to footer buttons
        }
    }

    /**
     * Collect per-integration error banners to show across onboarding + dashboard.
     *
     * @return list<array{id: string, employee_id: string, provider: string, label: string, status: string, error_message: ?string}>
     */
    private function collectIntegrationErrors(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return [];
        }

        $rows = Integration::query()
            ->whereIn('status', Integration::ERROR_STATUSES)
            ->whereHas('aiEmployee', fn ($q) => $q->where('user_id', $user->id))
            ->with('aiEmployee:id,user_id')
            ->get();

        return array_values($rows->map(function (Integration $i): array {
            return [
                'id' => $i->id,
                'employee_id' => $i->ai_employee_id,
                'provider' => $i->provider->value,
                'label' => $i->provider->label(),
                'status' => (string) $i->status,
                'error_message' => $i->error_message,
            ];
        })->all());
    }
}
