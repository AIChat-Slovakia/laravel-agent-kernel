<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\EmployeeStatus;
use App\Logging\HasLogContext;
use App\Models\AiEmployee;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Agent\EmployeeProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Provisions an AI employee in-process (ADR-0024 §33): mint the LiteLLM key,
 * create the workspace, and seed the central KB — seconds, no cloud VM. Every
 * creation path funnels through this job so the provisioning logic lives once.
 */
final class ProvisionEmployee implements HasLane, HasReliabilityProfile, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, HasLogContext, InteractsWithQueue, Queueable, Reliable, RoutedByLane, SerializesModels;

    public function logContext(): array
    {
        return [
            'subsystem' => 'business',
            'flow' => 'provisioning',
            'employee_id' => $this->employee->id,
            'user_id' => $this->employee->user_id,
        ];
    }

    public int $tries = 2;

    public int $backoff = 60;

    public int $timeout = 600; // generous buffer; the in-process provision (LiteLLM mint + KB/workspace seed) takes seconds

    public int $uniqueFor = 600;

    public function __construct(
        private readonly AiEmployee $employee,
    ) {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Provisioning;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::Critical;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::AtMostOnce;
    }

    public function uniqueId(): string
    {
        return 'provision-employee-'.$this->employee->id;
    }

    public function handle(): void
    {
        Log::info('ProvisionEmployee: provisioning in-process (no VM)', [
            'employee_id' => $this->employee->id,
            'attempt' => $this->attempts(),
            'current_status' => $this->employee->status->value,
        ]);

        app(EmployeeProvisioner::class)->provision($this->employee);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('ProvisionEmployee: Provisioning permanently failed', [
            'employee_id' => $this->employee->id,
            'error' => $exception->getMessage(),
        ]);

        $this->updateStatus(EmployeeStatus::ERROR, "Provisioning permanently failed: {$exception->getMessage()}");
    }

    private function updateStatus(EmployeeStatus $status, string $message): void
    {
        $this->employee->update(['status' => $status]);
        $this->employee->activityLogs()->create([
            'type' => $status->value,
            'message' => $message,
        ]);
    }
}
