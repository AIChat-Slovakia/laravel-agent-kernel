<?php

declare(strict_types=1);

namespace App\Services\Agent\Admission;

/**
 * Why a turn cannot run yet (ADR-0041 §C, ENG-816). Both render as the "waiting
 * for your agent" UI; the reason distinguishes the two contention sources.
 */
enum WaitReason: string
{
    /** The agent already holds all of its per-agent slots in this band. */
    case AgentBusy = 'agent_busy';

    /** The band's global cap on the shared worker pool is full. */
    case BandSaturated = 'band_saturated';

    /**
     * An earlier interactive turn in the SAME conversation is still running
     * (ENG-833). The agent may well have a free per-agent slot — this contention
     * is about the transcript, not the pool: two turns producing into one thread
     * would interleave their answers, and the second would have been composed
     * without seeing the first one's reply.
     */
    case ConversationBusy = 'conversation_busy';
}
