<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AiEmployee;
use Illuminate\Http\JsonResponse;

/**
 * Employee status polling for the show page and billing card. (The VM
 * lifecycle actions — deploy/stop/restart — were removed with the runtime
 * collapse; the laravel runtime is provisioned in-process and has no VM to
 * act on.)
 */
final class EmployeeActionController extends Controller
{
    public function status(AiEmployee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $employee->load(['activityLogs' => fn ($q) => $q->latest()->limit(20)]);

        /** @var \App\Models\EmployeeLlmUsage|null $llmUsage */
        $llmUsage = $employee->llmUsage;

        return response()->json([
            'status' => $employee->status,
            'ip_address' => $employee->ip_address,
            'gateway_url' => $employee->gateway_url,
            'last_health_check' => $employee->last_health_check,
            'health_failures' => $employee->health_failures,
            'runtime_suspended_at' => $employee->runtime_suspended_at?->toISOString(),
            'runtime_suspend_reason' => $employee->runtime_suspend_reason,
            'activity_logs' => $employee->activityLogs,
            'pipeline_stage' => null,
            'provisioning_started_at' => $employee->created_at?->toISOString(),
            'llm_usage' => $llmUsage ? [
                'total_cost' => $llmUsage->total_cost,
                'input_tokens' => $llmUsage->input_tokens,
                'output_tokens' => $llmUsage->output_tokens,
                'call_count' => $llmUsage->call_count,
                'usage_limit' => $llmUsage->usage_limit,
                'usage_percent' => $llmUsage->usagePercent(),
                'period_cost_usd' => (float) $llmUsage->current_period_cost_usd,
                'period_started_at' => $llmUsage->current_period_started_at?->toISOString(),
                'synced_at' => $llmUsage->synced_at?->toISOString(),
            ] : null,
        ]);
    }
}
