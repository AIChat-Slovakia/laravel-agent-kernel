<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\LiteLlmKeyException;
use App\Models\AiEmployee;
use App\Models\EmployeeLlmUsage;
use App\Models\LiteLlmSpendSnapshot;
use App\Models\LlmUsageSnapshot;
use App\Observability\Alerting\Signal;
use App\Observability\Alerting\SignalReporter;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Billing\TokenCostCalculator;
use App\Services\Billing\TurnUsage;
use App\Services\LiteLlmKeyService;
use App\Services\LiteLlmSpendLog;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pulls /key/info from the LiteLLM proxy for every employee with a stored
 * virtual key and audits proxy-side spend against the platform ledger.
 *
 * Credits are debited in-process per turn (ENG-619, ChatTurnRunner) and ENG-714
 * removed this job's debit path, so this is **audit-only**: it persists a
 * LiteLlmSpendSnapshot row and reports drift between the two sides.
 *
 * ⚠️ The two sides are not the same quantity, and getting that wrong is what
 * produced 20,160 log records a day (ENG-920, ADR-0045 §J). We mint keys with
 * `budget_duration: '1d'` (LiteLlmKeyService::mint), so LiteLLM's reset job
 * zeroes each key's `spend` at the daily boundary — verified on prod, where one
 * employee's proxy spend climbed to $6.39 and dropped to exactly $0 at the
 * boundary while the ledger held $17.25 lifetime. `/key/info` therefore reports
 * **spend in the current budget window**, while EmployeeLlmUsage.total_cost is
 * **lifetime cumulative**. Comparing them directly is permanently breached for
 * any employee past $1 of lifetime cost, which is why the old check could only
 * ever say "drift" and never produce a true negative.
 *
 * So the audit compares window against window: the proxy's window spend against
 * the ledger cost accrued since that window opened, derived from the cumulative
 * total banked in llm_usage_snapshots.
 */
final class ReconcileLiteLlmSpend implements HasLane, HasReliabilityProfile, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, Reliable, RoutedByLane, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * Absolute floor on what counts as drift, in USD. Percentage tolerance is
     * meaningless on a window that starts at zero every day.
     */
    private const DRIFT_FLOOR_USD = 1.00;

    /**
     * LiteLLM applies budget resets from a background rescheduler (~10 min
     * cadence), not exactly on the boundary — observed on prod as a reset
     * landing ~50 minutes into the new window. Inside that grace the proxy may
     * still be reporting the previous window's total against a ledger window
     * that has already rolled, so the two are not comparable yet.
     */
    private const WINDOW_GRACE_MINUTES = 90;

    /** @var array<string, int> reasons this run could not compare, by count */
    private array $skipped = [];

    public function __construct()
    {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Bulk;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::BestEffort;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::AtMostOnce;
    }

    public function handle(LiteLlmKeyService $liteLlmKeys): void
    {
        $count = 0;

        AiEmployee::query()
            ->whereNotNull('litellm_key')
            ->chunkById(50, function ($employees) use ($liteLlmKeys, &$count): void {
                foreach ($employees as $employee) {
                    $this->reconcileOne($liteLlmKeys, $employee);
                    $count++;
                }
            });

        // One line per run, never per employee — a per-employee "could not
        // compare" line is how the flood this job used to produce got started.
        Log::info('ReconcileLiteLlmSpend: completed', [
            'employees_checked' => $count,
            'not_comparable' => $this->skipped,
        ]);
    }

    private function reconcileOne(
        LiteLlmKeyService $liteLlmKeys,
        AiEmployee $employee,
    ): void {
        try {
            $info = $liteLlmKeys->info((string) $employee->litellm_key);
        } catch (LiteLlmKeyException $e) {
            Log::warning('ReconcileLiteLlmSpend: /key/info failed', [
                'employee_id' => $employee->id,
                'http_status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $keyInfo = is_array($info['info'] ?? null) ? $info['info'] : $info;
        $reportedSpend = (float) ($keyInfo['spend'] ?? 0.0);

        $windowStart = $this->windowStart($keyInfo);

        // ENG-895: `spend` is a DOLLAR figure, and on a subscription-backed route
        // LiteLLM has no price for the model and defaults it to 0.0 SILENTLY — no
        // warning, no null, just a plausible-looking zero. Tokens are real on every
        // route, so the authoritative figure is priced locally from the proxy's own
        // request log. `spend` is still read, but only to check it against the
        // tokens: see priceWindow().
        $priced = $windowStart instanceof CarbonImmutable
            ? $this->priceWindow($employee, $windowStart, $reportedSpend)
            : null;

        // Tokens are authoritative only when there ARE tokens. An empty request log
        // is a SUCCESSFUL read carrying no evidence, and letting it price the window
        // at $0 would override a real `/key/info` figure — the same silent zero this
        // ticket exists to remove, just pointing the other way.
        $windowSpend = ($priced !== null && $priced['rows'] > 0)
            ? $priced['cost_usd']
            : $reportedSpend;

        LiteLlmSpendSnapshot::create([
            'ai_employee_id' => $employee->id,
            // Window spend, not lifetime — see the class docblock. Locally priced
            // from token counts when the request log could be read, so this column
            // means the same thing on a metered and a flat-rate route.
            'spend_usd' => $windowSpend,
            'raw_payload' => $priced === null ? $info : $info + ['_local_pricing' => $priced],
            'created_at' => now(),
        ]);

        if (! $windowStart instanceof CarbonImmutable) {
            $this->skip('no_budget_window');

            return;
        }

        if ($windowStart->diffInMinutes(now()) < self::WINDOW_GRACE_MINUTES) {
            $this->skip('within_reset_grace');

            return;
        }

        $ledgerWindowCost = $this->ledgerCostSince($employee, $windowStart);

        // No banked cumulative from before the window opened, so we cannot
        // derive what the ledger accrued inside it. If the proxy also reports
        // nothing, there is genuinely nothing to compare and we stay quiet;
        // if it reports real spend we have no record of, that is the drift.
        if ($ledgerWindowCost === null && $windowSpend <= self::DRIFT_FLOOR_USD) {
            $this->skip('no_ledger_baseline');

            return;
        }

        if ($ledgerWindowCost !== null) {
            $tolerance = max(self::DRIFT_FLOOR_USD, $windowSpend * 0.10);
            if (abs($windowSpend - $ledgerWindowCost) <= $tolerance) {
                return;
            }
        }

        $this->reportDrift($employee, $windowStart, $windowSpend, $ledgerWindowCost);
    }

    /**
     * Price the key's window from the proxy's own request log (ENG-895).
     *
     * Tokens are summed per DEPLOYMENT (`azure/gpt-5.4`, `chatgpt/gpt-5.4`) and
     * priced through {@see TokenCostCalculator}, which already strips the provider
     * prefix and falls back to the `default` rate. That makes
     * `billing.model_pricing` the single cost authority on every route — which is
     * arguably where it should always have been — rather than branching on which
     * upstream answered. A branch would be a second reader of the same fact.
     *
     * ⚠️ We do NOT paper over the zero with `input_cost_per_token: 0` on the proxy.
     * That tidies the numbers and **disables budget enforcement**, removing the
     * defence-in-depth backstop `default_daily_budget` exists to provide.
     *
     * Returns null when the log could not be read, so the caller falls back to the
     * reported spend rather than silently recording a zero.
     *
     * @return array{cost_usd: float, total_tokens: int, tokens_by_model: array<string, int>, reported_spend_usd: float, rows: int}|null
     */
    private function priceWindow(
        AiEmployee $employee,
        CarbonImmutable $windowStart,
        float $reportedSpend,
    ): ?array {
        try {
            $usage = app(LiteLlmSpendLog::class)
                ->usageForKey((string) $employee->litellm_key, $windowStart);
        } catch (LiteLlmKeyException $e) {
            Log::warning('ReconcileLiteLlmSpend: /spend/logs failed', [
                'employee_id' => $employee->id,
                'http_status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $calculator = app(TokenCostCalculator::class);
        $cost = 0.0;

        foreach ($usage['tokens_by_model'] as $model => $tokens) {
            // The log reports only a total per row, not an input/output split we can
            // trust across providers, so the whole count is priced at the input
            // tier. That UNDER-states cost on output-heavy traffic and is the
            // deliberate direction to be wrong in for an audit: it makes the
            // ledger-vs-proxy comparison conservative rather than crying drift.
            $cost += $calculator->costUsd(new TurnUsage(
                inputTokens: $tokens,
                outputTokens: 0,
                cacheReadTokens: 0,
                cacheWriteTokens: 0,
                reasoningTokens: 0,
                callCount: 0,
                model: (string) $model,
            ));
        }

        // 🔑 The invariant that would have caught the subscription-route zero before
        // anyone had to research it: the proxy claims no spend while its own log
        // shows real tokens. Loud, and NOT a reason to write a zero row — the
        // locally priced figure above is what gets persisted.
        if ($reportedSpend <= 0.0 && $usage['total_tokens'] > 0) {
            Log::warning('litellm_spend_reads_zero_with_tokens', [
                'employee_id' => $employee->id,
                'reported_spend_usd' => $reportedSpend,
                'total_tokens' => $usage['total_tokens'],
                'tokens_by_model' => $usage['tokens_by_model'],
                'locally_priced_usd' => round($cost, 6),
                'note' => 'LiteLLM reported no spend for a window that logged tokens — expected on a subscription-backed route, a pricing-map gap otherwise.',
            ]);
        }

        return [
            'cost_usd' => round($cost, 6),
            'total_tokens' => $usage['total_tokens'],
            'tokens_by_model' => $usage['tokens_by_model'],
            'reported_spend_usd' => $reportedSpend,
            'rows' => $usage['rows'],
        ];
    }

    /**
     * Start of the proxy key's current budget window, from the reset time and
     * duration LiteLLM reports back on the key. Null when the key carries no
     * budget window at all — in which case `spend` really is lifetime and the
     * caller has nothing window-shaped to compare.
     *
     * @param  array<string, mixed>  $keyInfo
     */
    private function windowStart(array $keyInfo): ?CarbonImmutable
    {
        $resetAt = $keyInfo['budget_reset_at'] ?? null;
        $duration = $keyInfo['budget_duration'] ?? null;

        if (! is_string($resetAt) || $resetAt === '' || ! is_string($duration)) {
            return null;
        }

        try {
            $reset = CarbonImmutable::parse($resetAt)->utc();
        } catch (\Throwable) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/^(\d+)s$/', $duration, $m) => $reset->subSeconds((int) $m[1]),
            (bool) preg_match('/^(\d+)m$/', $duration, $m) => $reset->subMinutes((int) $m[1]),
            (bool) preg_match('/^(\d+)h$/', $duration, $m) => $reset->subHours((int) $m[1]),
            (bool) preg_match('/^(\d+)d$/', $duration, $m) => $reset->subDays((int) $m[1]),
            $duration === 'monthly' => $reset->subMonth(),
            default => null,
        };
    }

    /**
     * Ledger cost accrued since $windowStart: the live cumulative total minus
     * the cumulative total banked at the last snapshot before the window
     * opened. Null when no such baseline exists inside the snapshot retention
     * window, because then the live total is lifetime and subtracting nothing
     * from it would reproduce the very bug this job had.
     */
    private function ledgerCostSince(AiEmployee $employee, CarbonImmutable $windowStart): ?float
    {
        $baseline = LlmUsageSnapshot::query()
            ->where('ai_employee_id', $employee->id)
            ->where('created_at', '<=', $windowStart)
            ->orderByDesc('created_at')
            ->value('total_cost');

        if ($baseline === null) {
            return null;
        }

        $usage = EmployeeLlmUsage::query()->find($employee->id);
        $current = $usage ? (float) $usage->total_cost : 0.0;

        return round(max(0.0, $current - (float) $baseline), 6);
    }

    /**
     * At most one drift record per employee per day. The cadence already keeps
     * this to one run a day (routes/console.php), but the throttle is what
     * holds if the cadence is ever changed back — ENG-920 exists because a
     * per-run emission on a per-minute schedule blacked out the observability
     * vendor for 23 days.
     */
    private function reportDrift(
        AiEmployee $employee,
        CarbonImmutable $windowStart,
        float $windowSpend,
        ?float $ledgerWindowCost,
    ): void {
        $key = "litellm_spend_drift:{$employee->id}:".now()->toDateString();
        if (! Cache::add($key, true, now()->endOfDay())) {
            return;
        }

        Log::warning('litellm_spend_drift', [
            'employee_id' => $employee->id,
            'window_started_at' => $windowStart->toIso8601String(),
            'proxy_window_spend_usd' => round($windowSpend, 6),
            'ledger_window_cost_usd' => $ledgerWindowCost,
            'delta_usd' => $ledgerWindowCost === null
                ? null
                : round($windowSpend - $ledgerWindowCost, 6),
            'reason' => $ledgerWindowCost === null ? 'unattributed_proxy_spend' : 'window_delta',
        ]);

        // ENG-918 §9: the log line above is not a channel — prod's log carries ~17,000
        // warnings a day and nothing reads it. Reported through the registry as well so
        // the daily digest has a readable source rather than an always-empty heading.
        app(SignalReporter::class)->detected(
            signal: Signal::SpendDrift,
            identity: 'litellm|'.$employee->id,
            // Digest rung, so no severity glyph.
            headline: 'LiteLLM spend drift',
            fields: [
                'Provider' => 'litellm',
                'Tenant' => $employee->id,
                'Proxy' => round($windowSpend, 4),
                'Ledger' => $ledgerWindowCost === null ? null : round($ledgerWindowCost, 4),
                'Reason' => $ledgerWindowCost === null ? 'unattributed proxy spend' : 'window delta',
            ],
        );
    }

    private function skip(string $reason): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }
}
