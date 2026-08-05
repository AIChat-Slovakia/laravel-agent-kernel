<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\TurnBiller;
use App\Models\AiEmployee;
use App\Models\EmployeeLlmUsage;
use App\Models\LlmUsageSnapshot;
use Illuminate\Support\Facades\DB;

/**
 * The default {@see TurnBiller}: accumulates each turn's real token usage onto the
 * agent's running totals and writes one immutable snapshot row per turn. It
 * charges nothing — there is no balance to debit and no suspension to trigger.
 *
 * Two rows, two jobs:
 *
 *  - `employee_llm_usage` is the running cumulative per agent (one row, updated in
 *    place). Read it for "what has this agent cost so far".
 *  - `llm_usage_snapshots` is append-only, one row per turn, carrying the model and
 *    the turn's own deltas. Read it for per-turn forensics and cost-over-time.
 *
 * The read-then-write on the cumulative row is safe because the per-agent turn
 * lock serialises an agent's turns; the whole thing is wrapped in a transaction so
 * a mid-write failure cannot leave the cumulative and the snapshot disagreeing.
 */
final class RecordingTurnBiller implements TurnBiller
{
    public function __construct(private readonly TokenCostCalculator $calculator) {}

    public function bill(AiEmployee $employee, TurnUsage $usage): void
    {
        // A no-op turn gets no row at all — a zero snapshot would read as a real
        // turn that cost nothing, which is a different and misleading claim.
        if ($usage->isEmpty()) {
            return;
        }

        $turnCost = $this->calculator->costUsd($usage);
        $inputTokens = $usage->totalInputTokens();
        $outputTokens = $usage->totalOutputTokens();

        DB::transaction(function () use ($employee, $usage, $turnCost, $inputTokens, $outputTokens): void {
            $row = EmployeeLlmUsage::query()->find($employee->id);

            $totals = [
                'ai_employee_id' => $employee->id,
                'total_cost' => (float) ($row?->total_cost ?? 0) + $turnCost,
                'input_tokens' => (int) ($row?->input_tokens ?? 0) + $inputTokens,
                'output_tokens' => (int) ($row?->output_tokens ?? 0) + $outputTokens,
                'call_count' => (int) ($row?->call_count ?? 0) + $usage->callCount,
                'synced_at' => now(),
            ];

            EmployeeLlmUsage::query()->updateOrCreate(
                ['ai_employee_id' => $employee->id],
                $totals,
            );

            LlmUsageSnapshot::query()->create([
                'ai_employee_id' => $employee->id,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'call_count' => $usage->callCount,
                'total_cost' => $turnCost,
                'raw_payload' => [
                    'source' => 'in_process',
                    'model' => $usage->model,
                    'turn_cost_usd' => $turnCost,
                    'turn_input_tokens' => $inputTokens,
                    'turn_output_tokens' => $outputTokens,
                    'turn_call_count' => $usage->callCount,
                ],
                'created_at' => now(),
            ]);
        });
    }
}
