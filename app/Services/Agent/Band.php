<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * The fairness band of an Agents-lane turn (ADR-0041 §C, ENG-815). Binary by
 * design — it matches the two reserved floors (interactive / scheduled), so
 * there is deliberately no third band.
 *
 *  - Interactive: a human is waiting now — chat questions and dashboard CTA
 *    "tasks" (a CTA collapses to a chat turn).
 *  - Scheduled: cron, plus the onboarding first-plan / competitor-scan fan-out
 *    (user-triggered but high-volume/batched, so it must never queue live chat
 *    behind a fan-out storm).
 *
 * Carried as an explicit dispatch-time decision, orthogonal to `origin`
 * (which stays overloaded telemetry). `run_subtask` stays inline — it is not a
 * job and has no band.
 */
enum Band: string
{
    case Interactive = 'interactive';
    case Scheduled = 'scheduled';
}
