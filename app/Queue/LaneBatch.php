<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Bus\Batch;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;

/**
 * Dispatches a batch of HasLane jobs pinned once to the children's lane
 * (ADR-0041 §B), closing the documented footgun where Bus::batch children
 * silently fall to `default` unless every call re-pins the connection.
 *
 * The children must be homogeneous (one lane) — a batch spanning lanes has no
 * single placement and is a mistake, so it is rejected fail-loud rather than
 * pinned to whichever child happens to be first.
 */
final class LaneBatch
{
    /**
     * @param  array<int, object>  $jobs  HasLane jobs; validated fail-loud below
     */
    public static function dispatch(array $jobs): Batch
    {
        return self::pending($jobs)->dispatch();
    }

    /**
     * A lane-pinned PendingBatch, so a caller can still chain ->name(),
     * ->allowFailures(), ->finally() etc. before dispatching — the batch is
     * already pinned to the children's lane, so those callers no longer touch
     * onConnection()/onQueue() (and cannot let the children fall to `default`).
     *
     * @param  array<int, object>  $jobs  HasLane jobs; validated fail-loud below
     */
    public static function pending(array $jobs): PendingBatch
    {
        $lane = self::homogeneousLane($jobs);
        $router = new LaneRouter;

        return Bus::batch($jobs)
            ->onConnection($router->connection($lane))
            ->onQueue(self::homogeneousQueue($jobs, $lane));
    }

    /**
     * The queue a batch/chain of these children must be pinned to.
     *
     * A batch has exactly ONE placement: `Batch::add()` pushes every child with
     * the batch's queue (`bulk($jobs, '', $options['queue'])`), and a chain's
     * `allOnQueue()` overwrites the first job's, so a child's own $queue property
     * is discarded. The lane default alone is therefore too coarse — an
     * AgentTurnJob re-stamps its lane queue with its band (`agents-interactive` /
     * `agents-scheduled`), and pinning to the lane default would silently strip
     * that band off every batched turn.
     *
     * So read the children's already-stamped queue and honour it when they agree.
     * Children that disagree have no single placement — the same mistake as a
     * mixed-lane batch — so reject them fail-loud rather than demote some of them.
     *
     * @param  array<int, object>  $jobs
     */
    public static function homogeneousQueue(array $jobs, Lane $lane): string
    {
        $default = (new LaneRouter)->queue($lane);

        $queues = [];
        foreach ($jobs as $job) {
            // Queueable::$queue, as stamped by RoutedByLane (+ any band override).
            // A child that never stamped one falls back to the lane default.
            $queue = is_string($job->queue ?? null) && $job->queue !== '' ? $job->queue : $default;
            $queues[$queue] = true;
        }

        if (count($queues) > 1) {
            throw new InvalidArgumentException(
                'LaneBatch children must share one queue; got: '.implode(', ', array_keys($queues)).'.'
            );
        }

        return (string) array_key_first($queues);
    }

    /**
     * @param  array<int, object>  $jobs  HasLane jobs; validated fail-loud
     */
    public static function homogeneousLane(array $jobs): Lane
    {
        if ($jobs === []) {
            throw new InvalidArgumentException('LaneBatch requires at least one job.');
        }

        $first = null;
        $lanes = [];
        foreach ($jobs as $job) {
            if (! $job instanceof HasLane) {
                throw new InvalidArgumentException('Every job in a LaneBatch must implement HasLane.');
            }
            $lane = $job->lane();
            $first ??= $lane;
            $lanes[$lane->value] = true;
        }

        if (count($lanes) > 1) {
            throw new InvalidArgumentException(
                'LaneBatch children must share one lane; got: '.implode(', ', array_keys($lanes)).'.'
            );
        }

        // Non-null: the empty guard above ensures the loop ran and set $first.
        return $first;
    }
}
