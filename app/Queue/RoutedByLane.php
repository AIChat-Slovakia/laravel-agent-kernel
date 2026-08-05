<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * Pins a HasLane job onto its lane's placement (ADR-0041 §B) through the single
 * LaneRouter, so a plain dispatch($job) auto-routes with no onQueue()/
 * onConnection() at the call site — the ~15 dispatch-site smears delete.
 *
 * Routing is applied by stamping the job's $connection / $queue properties,
 * because that is what Laravel actually reads when placing a queued job
 * (Dispatcher::dispatchToQueue reads $command->connection / $command->queue).
 * The viaConnection()/viaQueue() hooks are deliberately NOT used here: Laravel
 * consults those only for queued event listeners and notifications, never for
 * ShouldQueue jobs — wiring them would be a silent no-op that routes every job
 * to `default`.
 *
 * A thin adapter over the deep LaneRouter: it holds no placement knowledge of
 * its own, only forwards this job's lane() to the single router. Each job calls
 * routeToLane() from its constructor (after the state lane() depends on is set).
 *
 * @phpstan-require-implements HasLane
 */
trait RoutedByLane
{
    /**
     * Stamp this job's connection + queue from its declared lane. Returns $this
     * so a constructor can `return`-chain it if it likes.
     *
     * @return $this
     */
    public function routeToLane(): static
    {
        $router = new LaneRouter;
        $lane = $this->lane();

        $this->onConnection($router->connection($lane));
        $this->onQueue($router->queue($lane));

        return $this;
    }
}
