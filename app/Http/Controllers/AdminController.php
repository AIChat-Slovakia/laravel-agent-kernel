<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\EmployeeStatus;
use App\Exceptions\AgentTransferException;
use App\Jobs\ResumeAllEmployeeRuntime;
use App\Models\AdminAuditLog;
use App\Models\AiEmployee;
use App\Models\SlackInstallation;
use App\Models\User;
use App\Models\UserSlackWorkspace;
use App\Services\Agent\AgentTransferService;
use App\Services\BillingService;
use App\Services\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-scoped admin dashboard: account state and the actions that change it
 * (activate, top up, skip onboarding, transfer an agent), a Slack-as-agent
 * message form, and the picker feeding the Observability tab.
 *
 * Per-agent health lives in that tab, which reads the admin observability API
 * directly — this controller deliberately builds no agent list of its own, so
 * the page carries one source of per-agent truth rather than two.
 *
 * The EnsureIsAdmin middleware gates access; everything below is filtered by
 * the auth user's id, never a request-supplied identifier.
 */
final class AdminController extends Controller
{
    public function index(Request $request, CreditService $credits, BillingService $billing): Response
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $workspace = $this->resolvePrimaryWorkspace($user->id);

        $channels = [];
        $workspacePayload = null;

        if ($workspace !== null) {
            $installation = $workspace->installation;

            if ($installation !== null) { // @phpstan-ignore notIdentical.alwaysTrue (BelongsTo can resolve to null at runtime)
                $workspacePayload = [
                    'id' => $workspace->id,
                    'team_id' => $installation->team_id,
                    'team_name' => $installation->team_name,
                ];
                $channels = $this->fetchPostableChannels($installation);
            }
        }

        $predefined = collect((array) config('admin.slack_predefined_messages', []))
            ->map(fn ($text, $id) => ['id' => (string) $id, 'text' => (string) $text])
            ->values()
            ->all();

        return Inertia::render('Admin/Dashboard', [
            'workspace' => $workspacePayload,
            'channels' => $channels,
            'predefined_messages' => $predefined,
            'message_max_length' => (int) config('admin.slack_message_max_length', 4000),
            'credit_balance' => $credits->balance($user),
            'credit_top_up_options' => $this->creditTopUpOptions(),
            'subscription_active' => $billing->subscriptionActive($user),
            'transferable_agents' => $this->transferableAgents($user->id),
            'onboarded' => $user->onboarded_at !== null,
            'dashboard_url' => route('dashboard'),
            'observability_agents' => $this->observabilityAgents($user->id),
            'horizon_url' => (string) config('observability.horizon_url', ''),
        ]);
    }

    /**
     * Reset the acting user's account (and only theirs).
     *
     * Hard-coded to operate on auth()->user()->id so a request body cannot
     * target a different user. The artisan command also cross-checks the
     * email against the User row as a final guard.
     */
    public function resetSelf(Request $request): RedirectResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $request->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        if ($request->input('email') !== $user->email) {
            $this->audit($request, $user->id, 'reset_self', 'failed', [
                'reason' => 'email_mismatch',
            ], 'Typed email did not match account email.');

            throw ValidationException::withMessages([
                'email' => 'The email you entered does not match your account email.',
            ]);
        }

        $userId = $user->id;
        $userEmail = $user->email;

        $this->audit($request, $userId, 'reset_self', 'attempted', [
            'with_slack_installation' => true,
        ]);

        try {
            $exitCode = Artisan::call('user:reset', [
                'user_id' => $userId,
                'email' => $userEmail,
                '--with-slack-installation' => true,
            ]);
        } catch (\Throwable $e) {
            Log::error('Admin reset-self: artisan threw', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            $this->audit($request, $userId, 'reset_self', 'failed', null, $e->getMessage());

            throw ValidationException::withMessages([
                'email' => 'Reset failed: '.$e->getMessage(),
            ]);
        }

        if ($exitCode !== 0) {
            $this->audit($request, $userId, 'reset_self', 'failed', [
                'exit_code' => $exitCode,
                'output' => Artisan::output(),
            ]);

            throw ValidationException::withMessages([
                'email' => 'Reset failed (exit code '.$exitCode.'). Contact engineering.',
            ]);
        }

        $this->audit($request, $userId, 'reset_self', 'success');

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/')->with('success', 'Your account has been reset.');
    }

    /**
     * Top up the acting admin's own credit balance.
     *
     * This intentionally ignores any target identifier in the request body so
     * the self-scoped admin dashboard cannot grant credits to another user.
     */
    public function topUpCredits(Request $request, CreditService $credits): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'amount' => ['required', 'integer', Rule::in($this->creditTopUpOptions())],
        ]);

        if ($validator->fails()) {
            $this->audit($request, $user->id, 'credit_top_up', 'failed', [
                'reason' => 'invalid_amount',
                'amount' => $request->input('amount'),
            ], 'Invalid credit top-up amount.');

            throw new ValidationException($validator);
        }

        $amount = (int) $validator->validated()['amount'];

        $this->audit($request, $user->id, 'credit_top_up', 'attempted', [
            'amount' => $amount,
        ]);

        try {
            $transaction = $credits->award(
                user: $user,
                amount: $amount,
                type: 'manual_grant',
                description: 'Admin dashboard credit top-up',
                metadata: [
                    'source' => 'admin_dashboard',
                    'admin_user_id' => $user->id,
                ],
                pool: 'manual',
                expiresAt: null,
            );

            $user->forceFill(['last_credit_alert_threshold' => 0])->save();
            $credits->syncUsageLimitsForUser($user);

            if ($user->aiEmployees()->whereNotNull('runtime_suspended_at')->exists()) {
                ResumeAllEmployeeRuntime::dispatch($user);
            }
        } catch (\Throwable $e) {
            Log::error('Admin credit top-up failed', [
                'user_id' => $user->id,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            $this->audit($request, $user->id, 'credit_top_up', 'failed', [
                'amount' => $amount,
            ], $e->getMessage());

            throw ValidationException::withMessages([
                'amount' => 'Credit top-up failed. Contact engineering.',
            ]);
        }

        $this->audit($request, $user->id, 'credit_top_up', 'success', [
            'amount' => $amount,
            'transaction_id' => $transaction->id,
            'balance_after' => $transaction->balance_after,
        ]);

        return response()->json([
            'ok' => true,
            'amount' => $transaction->amount,
            'balance' => $transaction->balance_after,
        ]);
    }

    /**
     * Activate a subscription for the acting user (self-scoped — the impersonated
     * user when impersonating, per AdminAccess). Synthetic, non-Stripe grant via
     * BillingService::grantManualSubscription. Mirrors topUpCredits' self-scoping.
     *
     * Activation ONLY — no plan choice, no credits. It takes no input at all.
     *
     * Activating, choosing a tier, and funding the account are three separate
     * decisions, and this control is only the first. The tier is immaterial
     * here: plans differ solely by price and credit allowance (config/billing.php),
     * nothing is feature-gated, and every plan is *named* after its credit
     * bundle — so offering a picker put a list of credit amounts next to a
     * button whose whole point is that it grants none. The prospect picks their
     * real tier at Stripe Checkout later, which is the only choice that bills.
     * Credits are the Credits tab's job — top up there if the demo needs to
     * actually run turns.
     *
     * The synthetic row is not a dead end: it carries a `sub_manual_` stripe_id,
     * which the checkout paths detect (BillingService::hasStripeBackedSubscription)
     * and route to real Stripe Checkout, and which invoice.paid then overwrites
     * in place. Activate → demo → transfer → the prospect still pays normally.
     */
    public function startSubscription(Request $request, BillingService $billing, CreditService $credits): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $planKey = (string) config('billing.default_plan');

        $this->audit($request, $user->id, 'subscription_start', 'attempted', [
            'plan' => $planKey,
        ]);

        try {
            $billing->grantManualSubscription($user, $planKey);

            // No credit award — see the docblock. The refresh below still runs
            // because an agent suspended for an EARLIER credit top-up should
            // come back the moment the plan is active and there is a balance to
            // spend; with a zero balance both calls are no-ops.
            $credits->syncUsageLimitsForUser($user);

            if ($credits->spendableBalance($user) > 0
                && $user->aiEmployees()->whereNotNull('runtime_suspended_at')->exists()) {
                ResumeAllEmployeeRuntime::dispatch($user);
            }
        } catch (\Throwable $e) {
            Log::error('Admin subscription activation failed', [
                'user_id' => $user->id,
                'plan' => $planKey,
                'error' => $e->getMessage(),
            ]);

            $this->audit($request, $user->id, 'subscription_start', 'failed', [
                'plan' => $planKey,
            ], $e->getMessage());

            return response()->json(
                ['message' => 'Subscription activation failed. Contact engineering.'],
                500,
            );
        }

        $this->audit($request, $user->id, 'subscription_start', 'success', [
            'plan' => $planKey,
        ]);

        return response()->json([
            'ok' => true,
            'balance' => $credits->spendableBalance($user),
            'subscription_active' => true,
        ]);
    }

    /**
     * Mark the acting user onboarded so they land straight on the dashboard.
     *
     * Self-scoped like every other action here — the impersonated user when
     * impersonating, which is the point: skip a prospect past the wizard mid-call.
     *
     * Deliberately NOT OnboardingService::completeOnboarding(): that is
     * *completing* onboarding, and it fires the research pipeline, brand-design
     * extraction and the Loops "finished" push. Skipping means skipping — this
     * flips `onboarded_at`, which is the only thing EnsureOnboarded reads, and
     * nothing else. The consequence is an agent with no researched brand
     * context; run onboarding properly if the demo needs that.
     *
     * Idempotent: an already-onboarded user is left alone rather than having
     * their original completion timestamp rewritten.
     */
    public function skipOnboarding(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        if ($user->onboarded_at === null) {
            $user->forceFill(['onboarded_at' => now()])->save();

            $this->audit($request, $user->id, 'onboarding_skip', 'success');
        }

        return response()->json([
            'ok' => true,
            'onboarded' => true,
            'redirect' => route('dashboard'),
        ]);
    }

    /**
     * Hand one of the acting user's agents to another account.
     *
     * The discovery-call flow: activate a plan here, build the outputs while
     * demoing, then transfer the agent to the prospect's real account — which
     * can still upgrade through Stripe afterwards, because the synthetic
     * subscription is detected and routed to Checkout rather than a plan swap.
     *
     * Self-scoped on the SOURCE side, like every other action here: the agent
     * must already belong to the acting (or impersonated) user, so a request
     * body cannot move somebody else's agent. The target is an arbitrary email
     * by necessity — that is the point of the operation.
     *
     * All the moving parts live in AgentTransferService, shared with
     * `php artisan agent:transfer`.
     */
    public function transferAgent(Request $request, AgentTransferService $transfers): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $validated = $request->validate([
            'agent_id' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'drop_integrations' => ['sometimes', 'boolean'],
        ]);

        $agent = AiEmployee::with('user')
            ->where('user_id', $user->id)
            ->whereKey($validated['agent_id'])
            ->first();

        if (! $agent) {
            $this->audit($request, $user->id, 'agent_transfer', 'failed', [
                'reason' => 'agent_not_owned',
                'agent_id' => $validated['agent_id'],
            ], 'Agent not found on this account.');

            return response()->json(['message' => 'Agent not found on this account.'], 422);
        }

        $target = User::query()->where('email', $validated['email'])->first();
        if (! $target) {
            $this->audit($request, $user->id, 'agent_transfer', 'failed', [
                'reason' => 'target_not_found',
                'agent_id' => $agent->id,
            ], 'No user with that email.');

            return response()->json(['message' => 'No account found with that email.'], 422);
        }

        $dropIntegrations = (bool) ($validated['drop_integrations'] ?? false);

        $this->audit($request, $user->id, 'agent_transfer', 'attempted', [
            'agent_id' => $agent->id,
            'to_user_id' => $target->id,
            'drop_integrations' => $dropIntegrations,
        ]);

        try {
            $steps = $transfers->transfer($agent, $target, $dropIntegrations);
        } catch (AgentTransferException $e) {
            $this->audit($request, $user->id, 'agent_transfer', 'failed', [
                'agent_id' => $agent->id,
                'to_user_id' => $target->id,
            ], $e->getMessage());

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Admin agent transfer failed', [
                'user_id' => $user->id,
                'agent_id' => $agent->id,
                'to_user_id' => $target->id,
                'error' => $e->getMessage(),
            ]);

            $this->audit($request, $user->id, 'agent_transfer', 'failed', [
                'agent_id' => $agent->id,
                'to_user_id' => $target->id,
            ], $e->getMessage());

            return response()->json(['message' => 'Transfer failed. Contact engineering.'], 500);
        }

        $this->audit($request, $user->id, 'agent_transfer', 'success', [
            'agent_id' => $agent->id,
            'to_user_id' => $target->id,
            'drop_integrations' => $dropIntegrations,
            'steps' => $steps,
        ]);

        return response()->json([
            'ok' => true,
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'to_email' => $target->email,
            'steps' => $steps,
        ]);
    }

    /**
     * Send a Slack message as the workspace bot.
     *
     * Hard-coded to use the acting user's first Slack workspace — never
     * trusts a workspace/team identifier from the request body.
     */
    public function sendSlackMessage(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $maxLen = (int) config('admin.slack_message_max_length', 4000);

        $validated = $request->validate([
            // Slack channel IDs are uppercase alphanumeric, length 9–24 in practice.
            'channel_id' => ['required', 'string', 'regex:/^[A-Z0-9]{6,32}$/'],
            'message' => ['required', 'string', 'min:1', 'max:'.$maxLen],
        ]);

        $messageText = trim((string) $validated['message']);

        if ($messageText === '') {
            throw ValidationException::withMessages([
                'message' => 'Message cannot be empty.',
            ]);
        }

        $workspace = $this->resolvePrimaryWorkspace($user->id);

        if ($workspace === null || $workspace->installation === null) { // @phpstan-ignore identical.alwaysFalse (BelongsTo can resolve to null at runtime)
            $this->audit($request, $user->id, 'slack_send', 'failed', [
                'reason' => 'no_workspace',
            ]);

            return response()->json([
                'message' => 'No Slack workspace connected.',
            ], 422);
        }

        $installation = $workspace->installation;

        $channels = $this->fetchPostableChannels($installation);
        $allowedIds = array_column($channels, 'id');

        if (! in_array($validated['channel_id'], $allowedIds, true)) {
            $this->audit($request, $user->id, 'slack_send', 'failed', [
                'reason' => 'channel_not_allowed',
                'channel_id' => $validated['channel_id'],
                'team_id' => $installation->team_id,
            ]);

            return response()->json([
                'message' => 'Channel is not in your bot\'s accessible channel list.',
            ], 422);
        }

        $channelName = collect($channels)->firstWhere('id', $validated['channel_id'])['name'] ?? null;

        try {
            $response = Http::withToken($installation->bot_token)
                ->timeout(10)
                ->post('https://slack.com/api/chat.postMessage', [
                    'channel' => $validated['channel_id'],
                    'text' => $messageText,
                ]);
        } catch (\Throwable $e) {
            Log::error('Admin Slack send: HTTP threw', [
                'user_id' => $user->id,
                'team_id' => $installation->team_id,
                'error' => $e->getMessage(),
            ]);
            $this->audit($request, $user->id, 'slack_send', 'failed', [
                'channel_id' => $validated['channel_id'],
                'channel_name' => $channelName,
                'team_id' => $installation->team_id,
                'message_length' => mb_strlen($messageText),
                'message_preview' => mb_substr($messageText, 0, 200),
            ], $e->getMessage());

            return response()->json([
                'message' => 'Failed to reach Slack: '.$e->getMessage(),
            ], 502);
        }

        $body = $response->json();

        if (! ($body['ok'] ?? false)) {
            $error = (string) ($body['error'] ?? 'unknown');

            $this->audit($request, $user->id, 'slack_send', 'failed', [
                'channel_id' => $validated['channel_id'],
                'channel_name' => $channelName,
                'team_id' => $installation->team_id,
                'message_length' => mb_strlen($messageText),
                'message_preview' => mb_substr($messageText, 0, 200),
                'slack_error' => $error,
            ], $error);

            return response()->json([
                'message' => 'Slack rejected the message: '.$error,
            ], 422);
        }

        $this->audit($request, $user->id, 'slack_send', 'success', [
            'channel_id' => $validated['channel_id'],
            'channel_name' => $channelName,
            'team_id' => $installation->team_id,
            'message_length' => mb_strlen($messageText),
            'message_preview' => mb_substr($messageText, 0, 200),
            'ts' => $body['ts'] ?? null,
        ]);

        return response()->json([
            'ok' => true,
            'channel_name' => $channelName,
            'ts' => $body['ts'] ?? null,
        ]);
    }

    /**
     * @return list<int>
     */
    private function creditTopUpOptions(): array
    {
        return range(1000, 10000, 1000);
    }

    /**
     * Agents the Observability tab can inspect, for its picker.
     *
     * Wider than {@see transferableAgents}: observability is read-only, so the
     * retired-runtime cohort is included — a legacy agent's tool-call and error
     * history is exactly the kind of thing an operator still needs to look at.
     * Only TERMINATING is dropped, since it is on its way out.
     *
     * @return list<array{id: string, name: string, status: string, debug_enabled: bool}>
     */
    private function observabilityAgents(string $userId): array
    {
        return array_values(
            AiEmployee::query()
                ->where('user_id', $userId)
                ->whereNot('status', EmployeeStatus::TERMINATING)
                ->orderByDesc('updated_at')
                ->get(['id', 'name', 'status', 'config'])
                ->map(fn (AiEmployee $employee): array => [
                    'id' => (string) $employee->id,
                    'name' => (string) $employee->name,
                    'status' => $employee->status->value,
                    'debug_enabled' => $employee->hasObservabilityDebug(),
                ])
                ->all(),
        );
    }

    /**
     * Agents the acting user can hand to another account. Drafts are included —
     * a freshly built demo agent is exactly the thing you transfer — but the
     * retired VM cohort is not, since AgentTransferService refuses those.
     *
     * @return list<array{id: string, name: string, status: string}>
     */
    private function transferableAgents(string $userId): array
    {
        return array_values(
            AiEmployee::query()
                ->where('user_id', $userId)
                ->where('runtime', AiEmployee::RUNTIME_LARAVEL)
                ->whereNot('status', EmployeeStatus::TERMINATING)
                ->orderByDesc('updated_at')
                ->get(['id', 'name', 'status'])
                ->map(fn (AiEmployee $employee): array => [
                    'id' => (string) $employee->id,
                    'name' => (string) $employee->name,
                    'status' => $employee->status->value,
                ])
                ->all(),
        );
    }

    /**
     * The user's first Slack workspace (and its installation eager-loaded).
     */
    private function resolvePrimaryWorkspace(string $userId): ?UserSlackWorkspace
    {
        return UserSlackWorkspace::query()
            ->where('user_id', $userId)
            ->with('installation')
            ->orderBy('created_at')
            ->first();
    }

    /**
     * Public/private channels the bot is a member of and can post to.
     * IMs and group DMs are excluded — this UI is for posting to channels.
     *
     * @return list<array{id: string, name: string}>
     */
    private function fetchPostableChannels(SlackInstallation $installation): array
    {
        $channels = [];
        $cursor = null;

        do {
            $params = [
                'types' => 'public_channel,private_channel',
                'limit' => 200,
                'exclude_archived' => true,
            ];

            if ($cursor !== null) {
                $params['cursor'] = $cursor;
            }

            try {
                $response = Http::withToken($installation->bot_token)
                    ->timeout(10)
                    ->get('https://slack.com/api/conversations.list', $params);
            } catch (\Throwable $e) {
                Log::warning('Admin: conversations.list threw', [
                    'team_id' => $installation->team_id,
                    'error' => $e->getMessage(),
                ]);
                break;
            }

            $data = $response->json();

            if (! ($data['ok'] ?? false)) {
                Log::warning('Admin: conversations.list error', [
                    'team_id' => $installation->team_id,
                    'error' => $data['error'] ?? 'unknown',
                ]);
                break;
            }

            foreach ($data['channels'] ?? [] as $ch) {
                if (! ($ch['is_member'] ?? false)) {
                    continue;
                }

                $channels[] = [
                    'id' => (string) $ch['id'],
                    'name' => (string) ($ch['name'] ?? $ch['id']),
                ];
            }

            $cursor = $data['response_metadata']['next_cursor'] ?? null;
            if ($cursor === '') {
                $cursor = null;
            }
        } while ($cursor);

        return $channels;
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    private function audit(
        Request $request,
        string $userId,
        string $action,
        string $status,
        ?array $context = null,
        ?string $error = null,
    ): void {
        try {
            AdminAuditLog::create([
                'user_id' => $userId,
                'action' => $action,
                'status' => $status,
                'context' => $context,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1024),
                'error' => $error,
            ]);
        } catch (\Throwable $e) {
            // Never let audit-log failure break an admin action.
            Log::error('Admin: audit log write failed', [
                'user_id' => $userId,
                'action' => $action,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
