<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Foundation\Bus\PendingChain;
use Illuminate\Support\Facades\Bus;

/**
 * Dispatches a chain of HasLane jobs pinned once to the children's lane
 * (ADR-0041 §B) — the Bus::chain counterpart to LaneBatch, closing the same
 * "children fall to `default`" footgun. Children must share one lane
 * (reuses LaneBatch's homogeneity guard).
 */
final class LaneChain
{
    /**
     * @param  array<int, object>  $jobs  HasLane jobs; validated fail-loud
     */
    public static function dispatch(array $jobs): void
    {
        self::pending($jobs)->dispatch();
    }

    /**
     * A lane-pinned PendingChain, so a caller can still chain ->catch() before
     * dispatching — the chain is already pinned to the children's lane, so those
     * callers no longer touch onConnection()/onQueue().
     *
     * @param  array<int, object>  $jobs  HasLane jobs; validated fail-loud
     */
    public static function pending(array $jobs): PendingChain
    {
        $lane = LaneBatch::homogeneousLane($jobs);
        $router = new LaneRouter;

        return Bus::chain($jobs)
            ->onConnection($router->connection($lane))
            // The children's own queue when they agree, not the lane default —
            // PendingChain::allOnQueue() discards each job's $queue, which would
            // otherwise strip an AgentTurnJob's band off the chain (see
            // LaneBatch::homogeneousQueue()).
            ->onQueue(LaneBatch::homogeneousQueue($jobs, $lane));
    }
}
