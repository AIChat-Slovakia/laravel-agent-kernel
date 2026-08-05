<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Queue\HasLane;
use App\Queue\HasReliabilityProfile;
use App\Queue\Idempotency;
use App\Queue\Lane;
use App\Queue\Reliable;
use App\Queue\RoutedByLane;
use App\Queue\Tier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ResumeAllEmployeeRuntime implements HasLane, HasReliabilityProfile, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, Reliable, RoutedByLane, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 60, 120];

    public int $timeout = 120;

    public function __construct(
        public readonly User $user,
    ) {
        $this->routeToLane();
    }

    public function lane(): Lane
    {
        return Lane::Crucial;
    }

    public function reliabilityTier(): Tier
    {
        return Tier::Standard;
    }

    public function idempotency(): Idempotency
    {
        return Idempotency::Idempotent;
    }

    public function handle(): void
    {
        $this->user->aiEmployees()
            ->whereNotNull('runtime_suspended_at')
            ->get()
            ->each(fn ($employee) => ResumeEmployeeRuntime::dispatch($employee));
    }
}
