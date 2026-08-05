<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\AiEmployee;
use App\Services\Billing\TurnUsage;

/**
 * The per-turn metering seam (ADR-0024 §25). ChatTurnRunner calls this once, after
 * the turn settles, with the real in-process token usage the runner accumulated.
 *
 * The shipped implementation ({@see \App\Services\Billing\RecordingTurnBiller})
 * records usage and charges nothing. Bind your own to meter, debit a balance, or
 * enforce a per-tenant ceiling.
 *
 * ## Two things worth knowing before you write one
 *
 * 1. **It must not throw.** The caller treats this as best-effort and swallows
 *    failures, because a metering hiccup must never break a turn the user already
 *    paid for in latency. If your implementation needs to *block* a turn, do it at
 *    admission time, not here — by then the tokens are already spent.
 *
 * 2. **It is not the only spend ceiling, and shouldn't be the first.** Each agent
 *    runs on its own LiteLLM virtual key with a daily budget
 *    (LITELLM_DEFAULT_DAILY_BUDGET), so the proxy already refuses a runaway agent
 *    upstream of this call — a hard stop that survives a bug in your biller.
 *    Treat this seam as accounting, and the key budget as the guard.
 */
interface TurnBiller
{
    /**
     * Record (and optionally charge for) one settled turn.
     *
     * An empty usage set means the turn produced nothing meterable; implementations
     * should no-op rather than write a zero row.
     */
    public function bill(AiEmployee $employee, TurnUsage $usage): void;
}
