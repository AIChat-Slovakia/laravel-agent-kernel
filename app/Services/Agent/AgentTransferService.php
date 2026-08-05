<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Exceptions\AgentTransferException;
use App\Exceptions\LiteLlmKeyException;
use App\Models\AiEmployee;
use App\Models\User;
use App\Services\CreditService;
use App\Services\LiteLlmKeyService;
use App\Services\Runtime\EmployeeRuntimeController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Move one agent, in full, from one account to another.
 *
 * Ownership is a single column — `ai_employees.user_id` — and every policy check
 * is plain equality against it, so the repoint alone flips access and drags the
 * ~22 `ai_employee_id` child tables (chat, KB, integrations, cron jobs, usage,
 * workspace files) along by FK. What it does NOT carry is why this class exists:
 *
 *  1. Brand identity lives on `users`, not the agent. BrandProfile falls back to
 *     `users.brand_name`/`brand_url` and the research pipeline resolves its
 *     subject through them, so a bare repoint points the agent at the new
 *     owner's (usually empty) brand and its own name reads back "(unknown)".
 *  2. Onboarding context is user-scoped but read per-agent (target market,
 *     the locked competitor list).
 *  3. `employee_llm_usage.usage_limit` is derived from the OWNER's balance.
 *  4. Suspension is a per-agent flag driven by owner credits, so a transferred
 *     agent would stay dead on a funded account or keep burning on a broke one.
 *  5. The LiteLLM key's metadata embeds `user_id` for spend attribution.
 *
 * Deliberately NOT moved: `chat_message_feedback.user_id` is authorship (who
 * clicked thumbs-down), not ownership, and rewriting it would forge history
 * against a unique(chat_message_id, user_id) index.
 *
 * Lives here rather than in the artisan command because the admin dashboard
 * drives the same operation — two implementations would drift, and this one is
 * mostly a list of easy-to-forget side effects.
 */
final class AgentTransferService
{
    /**
     * User-scoped tables holding the agent's brand/onboarding context. Each is
     * unique(user_id, <key>), so the target's colliding rows are dropped before
     * the source's are applied — the source always wins.
     *
     * @var array<string, string>
     */
    private const CONTEXT_TABLES = [
        'onboarding_answers' => 'question_key',
        'onboarding_scans' => 'source',
        'onboarding_suggestions' => 'section',
        'brand_nudge_dismissals' => 'view',
    ];

    public function __construct(
        private readonly CreditService $credits,
        private readonly LiteLlmKeyService $liteLlmKeys,
        private readonly EmployeeRuntimeController $runtime,
        private readonly ToolsViewRenderer $toolsView,
    ) {}

    /**
     * What a transfer WOULD do. Drives the CLI's --dry-run and the confirmation
     * copy in the admin UI, so both describe the same operation.
     *
     * @return array{
     *     agent_id: string, agent_name: string, from_email: string, to_email: string,
     *     context_mode: string, brand_name: ?string, brand_url: ?string,
     *     counts: array<string, int>, context_counts: array<string, int>,
     *     target_balance: int, will_suspend: bool
     * }
     */
    public function preview(AiEmployee $agent, User $to): array
    {
        $from = $agent->user;
        $balance = $this->credits->spendableBalance($to);

        return [
            'agent_id' => (string) $agent->id,
            'agent_name' => (string) $agent->name,
            'from_email' => (string) $from?->email,
            'to_email' => (string) $to->email,
            'context_mode' => $this->sourceKeepsAgents($agent) ? 'copy' : 'move',
            'brand_name' => $from?->brand_name,
            'brand_url' => $from?->brand_url,
            'counts' => [
                'chat_conversations' => $agent->chatConversations()->count(),
                'chat_messages' => $agent->chatMessages()->count(),
                'agent_documents' => $agent->agentDocuments()->count(),
                'integrations' => $agent->integrations()->count(),
                'cron_jobs' => $agent->cronJobs()->count(),
                'workspace_files' => $agent->workspaceFiles()->count(),
            ],
            'context_counts' => $from === null ? [] : $this->contextCounts($from),
            'target_balance' => $balance,
            'will_suspend' => $balance <= 0,
        ];
    }

    /**
     * Perform the transfer. Returns a short list of human-readable steps for
     * the caller to render.
     *
     * @return list<string>
     *
     * @throws AgentTransferException
     */
    public function transfer(AiEmployee $agent, User $to, bool $dropIntegrations = false): array
    {
        $from = $agent->user;

        if ($from !== null && $to->is($from)) {
            throw AgentTransferException::sameAccount((string) $to->email);
        }

        // The VM cohort is retired and AiEmployee::saving() throws on it. Fail
        // with a sentence rather than a LogicException from deep in the model.
        if ($agent->runtime !== AiEmployee::RUNTIME_LARAVEL) {
            throw AgentTransferException::retiredRuntime((string) $agent->id, (string) $agent->runtime);
        }

        $copyContext = $this->sourceKeepsAgents($agent);
        $steps = [];

        DB::transaction(function () use ($agent, $from, $to, $copyContext, $dropIntegrations, &$steps): void {
            $agent->user_id = $to->id;
            $agent->save();
            $steps[] = "Owner → {$to->email}";

            // Denormalized owner stamp written per tool call. Unlike feedback
            // authorship this really is ownership, so it follows the agent.
            $logs = DB::table('agent_tool_logs')
                ->where('ai_employee_id', $agent->id)
                ->update(['user_id' => $to->id]);
            $steps[] = "Re-stamped {$logs} agent_tool_logs row(s)";

            if ($from !== null) {
                $steps = array_merge(
                    $steps,
                    $this->transferBrand($from, $to),
                    $this->transferContextTables($from, $to, $copyContext),
                );
            }

            if ($dropIntegrations) {
                $dropped = $agent->integrations()->delete();
                $steps[] = "Disconnected {$dropped} integration(s) — the new owner must reconnect";
            }
        });

        $agent->refresh();

        // usage_limit is derived from the owner's balance, so both sides are
        // stale after the repoint.
        if ($from !== null) {
            $this->credits->syncUsageLimitsForUser($from);
        }
        $this->credits->syncUsageLimitsForUser($to);
        $steps[] = 'Recomputed usage limits for both accounts';

        $steps = array_merge($steps, $this->reconcileSuspension($agent, $to));
        $steps = array_merge($steps, $this->restampLiteLlmKey($agent));

        // The rendered tool surface is cached forever per agent and embeds the
        // connected-integration list, which --drop-integrations just changed.
        $this->toolsView->forget($agent);

        return $steps;
    }

    /**
     * Does the source account keep other agents once this one leaves? If so its
     * brand/onboarding rows are still feeding them and must be copied, not moved.
     */
    private function sourceKeepsAgents(AiEmployee $agent): bool
    {
        return AiEmployee::query()
            ->where('user_id', $agent->user_id)
            ->whereKeyNot($agent->getKey())
            ->exists();
    }

    /**
     * @return array<string, int>
     */
    private function contextCounts(User $from): array
    {
        $counts = [];
        foreach (array_keys(self::CONTEXT_TABLES) as $table) {
            $counts[$table] = DB::table($table)->where('user_id', $from->id)->count();
        }

        return $counts;
    }

    /**
     * `users.brand_name`/`brand_url` are what BrandProfile falls back to and what
     * the research pipeline resolves its subject from. Copied, never cleared on
     * the source: blanking it would break any agent that account keeps.
     *
     * @return list<string>
     */
    private function transferBrand(User $from, User $to): array
    {
        $brand = array_filter([
            'brand_name' => $from->brand_name,
            'brand_url' => $from->brand_url,
        ], static fn ($value): bool => filled($value));

        if ($brand === []) {
            return ['No brand_name/brand_url on the source account — skipped'];
        }

        $to->forceFill($brand)->save();

        return ['Brand → '.implode(', ', array_map(
            static fn (string $key, $value): string => "{$key}={$value}",
            array_keys($brand),
            $brand,
        ))];
    }

    /**
     * @return list<string>
     */
    private function transferContextTables(User $from, User $to, bool $copy): array
    {
        $steps = [];

        foreach (self::CONTEXT_TABLES as $table => $key) {
            $rows = DB::table($table)->where('user_id', $from->id)->get();
            if ($rows->isEmpty()) {
                continue;
            }

            DB::table($table)
                ->where('user_id', $to->id)
                ->whereIn($key, $rows->pluck($key)->all())
                ->delete();

            if (! $copy) {
                DB::table($table)->where('user_id', $from->id)->update(['user_id' => $to->id]);
                $steps[] = "Moved {$rows->count()} {$table} row(s)";

                continue;
            }

            DB::table($table)->insert($rows->map(static function (object $row) use ($to): array {
                $attributes = (array) $row;
                $attributes['user_id'] = $to->id;
                $attributes['id'] = (string) Str::uuid();

                return $attributes;
            })->all());
            $steps[] = "Copied {$rows->count()} {$table} row(s)";
        }

        return $steps;
    }

    /**
     * Suspension is `runtime_suspended_at` plus a blocked LiteLLM key. It is a
     * per-agent flag but a per-owner fact, so it has to be re-derived against
     * whoever pays now. Both calls are no-ops when the state already matches.
     *
     * @return list<string>
     */
    private function reconcileSuspension(AiEmployee $agent, User $to): array
    {
        if ($this->credits->spendableBalance($to) > 0) {
            if ($agent->runtime_suspended_at !== null) {
                $this->runtime->resume($agent);

                return ['Resumed runtime — new owner has credits'];
            }

            return [];
        }

        if ($agent->runtime_suspended_at === null) {
            $this->runtime->suspend($agent, 'credits_exhausted');

            return ['Suspended runtime — new owner has no spendable credits'];
        }

        return [];
    }

    /**
     * Best-effort: the key keeps working either way, but proxy-side spend
     * attribution would otherwise keep naming the previous owner.
     *
     * @return list<string>
     */
    private function restampLiteLlmKey(AiEmployee $agent): array
    {
        try {
            $this->liteLlmKeys->updateOwnerMetadata($agent);

            return ['Re-stamped LiteLLM key metadata with the new owner'];
        } catch (LiteLlmKeyException $e) {
            Log::warning('Agent transfer: LiteLLM metadata update failed', [
                'employee_id' => $agent->id,
                'http_status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ]);

            return ['LiteLLM metadata update failed — spend attribution still names the old owner'];
        }
    }
}
