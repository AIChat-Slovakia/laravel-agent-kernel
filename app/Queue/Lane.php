<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * The one closed vocabulary of queue lanes (ADR-0041 §A; CONTEXT.md "Queue lane").
 *
 * A job declares its lane via HasLane::lane() instead of a hand-typed
 * onQueue/onConnection string. Three criticality tiers for the general pool
 * (Interactive/Crucial/Bulk) plus two workload classes isolated by kind
 * (Agents/Provisioning). Each lane is one physical Horizon supervisor, so a
 * backlog in one lane cannot starve another. `default` is deliberately not a
 * lane — it survives only as a monitored, should-be-empty catch-all.
 */
enum Lane: string
{
    case Interactive = 'interactive';
    case Crucial = 'crucial';
    case Bulk = 'bulk';
    case Agents = 'agents';
    case Provisioning = 'provisioning';
}
