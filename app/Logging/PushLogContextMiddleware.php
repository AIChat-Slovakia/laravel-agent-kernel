<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * Job middleware. Wraps the job's handler in LogContext::scope so every
 * log emitted during the job carries the supplied labels. Pop-on-finally
 * means an exception inside the job still pops the context cleanly.
 */
final class PushLogContextMiddleware
{
    /** @param array<string, mixed> $labels */
    public function __construct(
        private readonly array $labels,
    ) {}

    public function handle(mixed $job, callable $next): mixed
    {
        return LogContext::scope($this->labels, fn () => $next($job));
    }
}
