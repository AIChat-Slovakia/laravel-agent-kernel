<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * Opt-in for queued jobs. Implementing classes return labels for their
 * lifecycle (subsystem, flow, employee_id, …); the trait registers a job
 * middleware that pushes them via LogContext::scope so every log emitted
 * during the job inherits them.
 *
 * Usage:
 *
 *   final class ProvisionEmployee implements ShouldQueue
 *   {
 *       use Dispatchable, Queueable, HasLogContext;
 *
 *       public function logContext(): array
 *       {
 *           return [
 *               'subsystem'   => 'business',
 *               'flow'        => 'provisioning',
 *               'employee_id' => $this->employee->id,
 *           ];
 *       }
 *   }
 */
trait HasLogContext
{
    /** @return array<string, mixed> */
    abstract public function logContext(): array;

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new PushLogContextMiddleware($this->logContext())];
    }
}
