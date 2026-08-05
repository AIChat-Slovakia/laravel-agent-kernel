<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * Facet B of a reliability profile (ADR-0041 §D / ENG-818): whether re-running
 * a job from the top after a partial/failed attempt converges to the same end
 * state with no duplicated external effect and no accumulation.
 *
 * Binary by design — there is deliberately no third "retry-until-first-mutation"
 * stance (that would re-import the per-run mutation tracking the ADR confines to
 * AgentTurnJob). When the author is genuinely unsure, they pick AtMostOnce
 * (fail-safe: corruption ≫ a page).
 */
enum Idempotency: string
{
    case Idempotent = 'idempotent';
    case AtMostOnce = 'at-most-once';
}
