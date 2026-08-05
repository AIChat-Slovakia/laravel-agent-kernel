<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Billing\TurnUsage;

/**
 * An {@see AgentTurnProducer} that reports the token usage of the turn it just
 * produced (ENG-619). The in-process laravel/ai producer implements this so
 * ChatTurnRunner can bill from real per-turn tokens; the VM producer does not
 * (its usage is reconciled out-of-band), so callers must feature-detect.
 */
interface TracksUsage
{
    /**
     * The usage of the most recent {@see AgentTurnProducer::chatStream()} call
     * on this instance, or null if none ran / the producer reported nothing.
     */
    public function lastTurnUsage(): ?TurnUsage;
}
