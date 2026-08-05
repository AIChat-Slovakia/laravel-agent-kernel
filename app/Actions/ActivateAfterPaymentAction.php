<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\EmployeeStatus;
use App\Jobs\ProvisionEmployee;
use App\Models\AiEmployee;

final class ActivateAfterPaymentAction
{
    public function execute(AiEmployee $employee): void
    {
        if (! in_array($employee->status, [
            EmployeeStatus::PENDING_PAYMENT,
            EmployeeStatus::DRAFT,
        ], true)) {
            return;
        }

        $employee->update(['status' => EmployeeStatus::PROVISIONING]);
        $employee->activityLogs()->create([
            'type' => 'activated',
            'message' => "Payment confirmed. \"{$employee->name}\" is now auto-provisioning...",
        ]);

        ProvisionEmployee::dispatch($employee);
    }
}
