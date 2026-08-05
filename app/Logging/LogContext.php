<?php

declare(strict_types=1);

namespace App\Logging;

use Closure;

/**
 * Process-wide structured-label state for log records.
 *
 * Middleware and job middleware push at lifecycle boundaries; integration services
 * and ad-hoc call sites use scope() for a block. \App\Logging\Processors\LabelsProcessor
 * reads current() on each emitted log record and merges the labels into the record's
 * `extra.labels` field — which Nightwatch's LogSensor then ships in its `extra` payload.
 *
 * Static state is acceptable for FPM (one process per request). For long-lived workers
 * (queue worker, Octane), the JobLogContextSubscriber and AttachLogContext::terminate()
 * call reset() at lifecycle boundaries so labels don't leak between units of work.
 */
final class LogContext
{
    /** @var array<int, array<string, mixed>> */
    private static array $stack = [];

    /**
     * Labels every log line carries unconditionally.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return ['source' => 'platform'];
    }

    /** @param array<string, mixed> $labels */
    public static function push(array $labels): void
    {
        self::$stack[] = $labels;
    }

    public static function pop(): void
    {
        array_pop(self::$stack);
    }

    /**
     * Run $fn with $labels merged into the current context, then pop them.
     *
     * @template T
     *
     * @param  array<string, mixed>  $labels
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function scope(array $labels, Closure $fn): mixed
    {
        self::push($labels);

        try {
            return $fn();
        } finally {
            self::pop();
        }
    }

    public static function reset(): void
    {
        self::$stack = [];
    }

    /**
     * Merged labels: defaults() + every layer pushed onto the stack, in order.
     *
     * Later layers override earlier ones for the same key. Null/empty values
     * are skipped so callers can pass optionals without scrubbing first.
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        $merged = self::defaults();
        foreach (self::$stack as $layer) {
            foreach ($layer as $key => $value) {
                if ($value !== null && $value !== '') {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }
}
