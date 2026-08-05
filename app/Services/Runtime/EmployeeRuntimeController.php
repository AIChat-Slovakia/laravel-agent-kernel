<?php

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Exceptions\LiteLlmKeyException;
use App\Models\AiEmployee;
use App\Services\LiteLlmKeyService;
use Illuminate\Support\Facades\Log;

final class EmployeeRuntimeController
{
    public function __construct(
        private readonly LiteLlmKeyService $liteLlmKeys,
    ) {}

    public function suspend(AiEmployee $employee, string $reason): void
    {
        $employee = $employee->fresh() ?? $employee;

        if ($employee->runtime_suspended_at !== null) {
            return;
        }

        // Blocking the LiteLLM key + the runtime_suspended_at flag IS the
        // suspension (ENG-622): turns refuse while it's set.
        $this->blockLiteLlmKey($employee);

        $employee->update([
            'runtime_suspended_at' => now(),
            'runtime_suspend_reason' => $reason,
        ]);

        $employee->activityLogs()->create([
            'type' => 'runtime_suspended',
            'message' => match ($reason) {
                'credits_exhausted' => 'Out of credits — your agent is paused until credits are replenished.',
                'subscription_canceled' => 'Subscription canceled — your agent is paused.',
                'payment_failed' => 'Payment failed repeatedly — your agent is paused.',
                default => 'Runtime suspended.',
            },
        ]);
    }

    public function resume(AiEmployee $employee): void
    {
        $employee = $employee->fresh() ?? $employee;

        if ($employee->runtime_suspended_at === null) {
            return;
        }

        $this->unblockLiteLlmKey($employee);

        $employee->update([
            'runtime_suspended_at' => null,
            'runtime_suspend_reason' => null,
        ]);

        $employee->activityLogs()->create([
            'type' => 'runtime_resumed',
            'message' => 'Credits replenished — your agent is active again.',
        ]);
    }

    /**
     * Block the per-agent virtual key on the LiteLLM proxy. Defense-in-depth on
     * top of stopping the gateway: even if a leaked key escaped the VM, the
     * proxy will reject it while the agent is suspended. Best-effort — proxy
     * unreachability never blocks a suspension.
     */
    private function blockLiteLlmKey(AiEmployee $employee): void
    {
        if (! is_string($employee->litellm_key) || $employee->litellm_key === '') {
            return;
        }

        try {
            $this->liteLlmKeys->block($employee->litellm_key);
        } catch (LiteLlmKeyException $e) {
            Log::warning('LiteLLM key block failed during suspend', [
                'employee_id' => $employee->id,
                'http_status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function unblockLiteLlmKey(AiEmployee $employee): void
    {
        if (! is_string($employee->litellm_key) || $employee->litellm_key === '') {
            return;
        }

        try {
            $this->liteLlmKeys->unblock($employee->litellm_key);
        } catch (LiteLlmKeyException $e) {
            Log::warning('LiteLLM key unblock failed during resume', [
                'employee_id' => $employee->id,
                'http_status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
