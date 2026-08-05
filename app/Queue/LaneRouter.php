<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * The single source of truth mapping a Lane to its (connection, queue)
 * (ADR-0041 §B). Every job routes through here via the RoutedByLane trait, so
 * placement lives in exactly one place instead of ~15 onQueue/onConnection
 * smears.
 *
 * Placements follow ADR-0041 §F. Bulk gets its own `bulk` connection
 * (retry_after 1860) because it inherits the ≤1800s deterministic-pipeline
 * fan-out; on the shared `redis` connection (retry_after 720) those jobs would
 * be re-reserved and double-run mid-flight. Interactive/Crucial share the
 * short-job `redis` connection; Agents and Provisioning keep their existing
 * connections so Build 1 changes no behavior.
 *
 * Every queue named here MUST appear in its lane's Horizon supervisor list —
 * a name no supervisor drains is a silent black hole, not a slow lane
 * (asserted by LaneConfigInvariantTest).
 */
final class LaneRouter
{
    /**
     * Lane => [connection, queue]. The connection names must match
     * config/queue.php; the per-lane retry_after > timeout invariant is
     * asserted by the config test (ADR-0041 §F, gatekeeper round).
     *
     * @var array<string, array{connection: string, queue: string}>
     */
    private const PLACEMENTS = [
        Lane::Interactive->value => ['connection' => 'redis', 'queue' => 'interactive'],
        Lane::Crucial->value => ['connection' => 'redis', 'queue' => 'crucial'],
        Lane::Bulk->value => ['connection' => 'bulk', 'queue' => 'bulk'],
        // Build 3 split the Agents lane into two band queues and pointed the
        // Horizon supervisor at `agents-interactive`/`agents-scheduled` only —
        // nothing drains a bare `agents` any more. So the lane's DEFAULT queue is
        // the fail-safe band (the same default AgentTurnJob's $band takes): an
        // AgentTurnJob re-stamps this with its own band, and every other
        // Agents-lane job (CompleteFirstPlanStep) plus LaneBatch/LaneChain — which
        // pin children to the lane queue and override the band — land on a queue a
        // worker actually reads.
        Lane::Agents->value => ['connection' => 'agents', 'queue' => 'agents-scheduled'],
        Lane::Provisioning->value => ['connection' => 'redis', 'queue' => 'provisioning'],
    ];

    public function connection(Lane $lane): string
    {
        return self::PLACEMENTS[$lane->value]['connection'];
    }

    public function queue(Lane $lane): string
    {
        return self::PLACEMENTS[$lane->value]['queue'];
    }
}
