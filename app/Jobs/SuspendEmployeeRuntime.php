<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AiEmployee;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use App\Services\Runtime\EmployeeRuntimeController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class SuspendEmployeeRuntime implements HasLane, HasReliabilityProfile, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, Reliable, RoutedByLane, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 60, 120];

    public int $timeout = 60;

    public function __construct(
        public readonly AiEmployee $employee,
        public readonly string $reason,
    ) {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Crucial;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::Critical;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::AtMostOnce;
    }

    public function handle(EmployeeRuntimeController $runtime): void
    {
        $runtime->suspend($this->employee, $this->reason);
    }
}
