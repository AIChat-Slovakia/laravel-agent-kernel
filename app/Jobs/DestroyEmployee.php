<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\EmployeeStatus;
use App\Exceptions\LiteLlmKeyException;
use App\Models\AiEmployee;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Agent\AgentFileStore;
use App\Services\LiteLlmKeyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DestroyEmployee implements HasLane, HasReliabilityProfile, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, Reliable, RoutedByLane, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 60, 120];

    public int $timeout = 300;

    public function __construct(
        private readonly AiEmployee $employee,
    ) {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Bulk;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::Standard;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::Idempotent;
    }

    /**
     * Tear down an employee: the per-agent LiteLLM key, the central KB rows, the
     * cron schedule, the workspace files, and every stored chat file. There is no
     * cloud provider, SSH, or gateway bus to touch. Leaves the employee row
     * `offline` with its credentials cleared, so no dangling secret survives.
     */
    public function handle(LiteLlmKeyService $liteLlmKeys): void
    {
        if (is_string($this->employee->litellm_key) && $this->employee->litellm_key !== '') {
            try {
                $liteLlmKeys->delete($this->employee->litellm_key);
            } catch (LiteLlmKeyException $e) {
                Log::warning('DestroyEmployee: LiteLLM key delete failed', [
                    'employee_id' => $this->employee->id,
                    'http_status' => $e->httpStatus,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->employee->agentDocuments()->delete();   // central KB (agents Postgres)
        $this->employee->cronJobs()->delete();          // platform-side schedule
        $this->employee->workspaceFiles()->delete();    // per-agent workspace files
        app(AgentFileStore::class)->purge($this->employee); // stored chat files

        $this->employee->activityLogs()->create([
            'type' => 'destroyed',
            'message' => 'Runtime resources cleaned up (KB, jobs, files).',
        ]);

        $this->employee->update([
            'status' => EmployeeStatus::OFFLINE,
            'litellm_key' => null,
            'litellm_key_alias' => null,
            'litellm_key_minted_at' => null,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        $this->employee->update(['status' => EmployeeStatus::ERROR]);
        $this->employee->activityLogs()->create([
            'type' => 'error',
            'message' => "Failed to destroy server: {$exception->getMessage()}",
        ]);
    }
}
