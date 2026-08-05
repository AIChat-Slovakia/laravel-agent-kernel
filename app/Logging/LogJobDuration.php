<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Support\Facades\Log;

/**
 * Job middleware that records how long a job's handler ran and emits it as a
 * structured log line ({@see $event}) with the supplied labels — so per-job
 * timing is queryable in Nightwatch/logs (ENG-568). Pair it with
 * {@see PushLogContextMiddleware} to also tag every log the job emits.
 *
 * The duration is captured in a `finally`, so a job that throws still logs its
 * (partial) timing with `ok => false` before the exception propagates.
 */
final class LogJobDuration
{
    /** @param array<string, mixed> $labels */
    public function __construct(
        private readonly string $event,
        private readonly array $labels = [],
    ) {}

    public function handle(mixed $job, callable $next): mixed
    {
        $start = hrtime(true);
        $ok = false;
        try {
            $result = $next($job);
            $ok = true;

            return $result;
        } finally {
            Log::info($this->event, array_merge($this->labels, [
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 1),
                'ok' => $ok,
            ]));
        }
    }
}
