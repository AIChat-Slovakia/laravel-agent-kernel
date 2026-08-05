<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Resets LogContext at job-lifecycle boundaries so a worker process running
 * many jobs doesn't carry labels from one job into the next.
 *
 * Per-job labels come from the HasLogContext trait via PushLogContextMiddleware
 * — this subscriber only handles cleanup.
 */
final class JobLogContextSubscriber
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen([
            JobProcessing::class,
            JobProcessed::class,
            JobFailed::class,
            JobExceptionOccurred::class,
        ], [self::class, 'onBoundary']);
    }

    public function onBoundary(): void
    {
        LogContext::reset();
    }
}
