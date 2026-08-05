<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\AiEmployee;
use App\Services\Agent\Admission\AdmissionResult;
use App\Services\Agent\Admission\Admitted;
use App\Services\Agent\Admission\Permit;
use App\Services\Agent\Admission\Wait;
use App\Services\Agent\Admission\WaitReason;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The Agents-lane admission broker (ADR-0041 §C, ENG-816) — the deep module
 * behind one small interface, `admit(turn) → Admitted | Wait`. It absorbs the
 * slot logic that was split across AgentTurnLock's `acquireInteractive`
 * (409-refuse) and `acquireBackgroundSlot` (release-loop) into a single policy:
 *
 *  - Per-agent serialization: each agent holds at most N slots per band
 *    (successors to `background_concurrency`), so one busy agent can't hog the
 *    pool. Contention here is `Wait(AgentBusy)`.
 *  - Reserved floors as fixed per-band caps on the shared worker pool
 *    (interactive ≤ 7 / scheduled ≤ 6 of 8), so neither band starves the other.
 *    Contention here is `Wait(BandSaturated)`.
 *
 *  - Per-conversation serialization for interactive turns (ENG-833): one thread
 *    answers one turn at a time, so a second ask sent while the first is still
 *    producing queues behind it instead of interleaving two replies into the
 *    same transcript. Contention here is `Wait(ConversationBusy)`. Scheduled
 *    turns are exempt: the first-plan / competitor fan-out deliberately runs
 *    several turns at once and its sequencing is the per-agent scheduled cap.
 *
 * All slot kinds are counting semaphores built from single-holder cache locks
 * (Redis in prod), each with a TTL that outlives the turn's wall clock — never
 * a bare INCR/DECR, which would leak a slot on a SIGKILLed worker (ENG-819).
 * Priority order (interactive drains before scheduled) is the queue-name split
 * `agents-interactive`/`agents-scheduled` under `balance=false`, not this class.
 *
 * Slots are taken narrowest-first (conversation → per-agent → global) and every
 * slot already held is released before returning `Wait`, so a denied turn leaves
 * nothing held.
 */
final class TurnAdmission
{
    public function admit(AiEmployee $employee, Band $band, ?int $conversationId = null): AdmissionResult
    {
        $ttl = $this->slotTtl();
        /** @var list<Lock> $held */
        $held = [];

        // Interactive only: the thread-serialization slot (see the class docblock).
        // A scheduled fan-out sharing one conversation must stay as wide as its
        // per-agent cap allows, so it never takes this slot.
        if ($conversationId !== null && $band === Band::Interactive) {
            $conversationSlot = $this->acquireFromPool("agents:admit:conversation:{$conversationId}", 1, $ttl);
            if ($conversationSlot === null) {
                return new Wait(WaitReason::ConversationBusy);
            }
            $held[] = $conversationSlot;
        }

        $perAgent = $this->acquireFromPool(
            "agents:admit:agent:{$employee->id}:{$band->value}",
            $this->perAgentCap($band),
            $ttl,
        );
        if ($perAgent === null) {
            $this->releaseAll($held);

            return new Wait(WaitReason::AgentBusy);
        }
        $held[] = $perAgent;

        $global = $this->acquireFromPool(
            "agents:admit:band:{$band->value}",
            $this->globalCap($band),
            $ttl,
        );
        if ($global === null) {
            $this->releaseAll($held);

            return new Wait(WaitReason::BandSaturated);
        }
        $held[] = $global;

        return new Admitted(new Permit($held));
    }

    /**
     * A counting semaphore of $slots single-holder locks: the first free slot
     * key wins. Returns the held Lock, or null when every slot is occupied.
     */
    private function acquireFromPool(string $prefix, int $slots, int $ttl): ?Lock
    {
        for ($slot = 0; $slot < $slots; $slot++) {
            $lock = Cache::lock("{$prefix}:{$slot}", $ttl);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** @param  list<Lock>  $locks */
    private function releaseAll(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (\Throwable) {
                // TTL will reclaim it regardless.
            }
        }
    }

    private function globalCap(Band $band): int
    {
        return max(1, (int) config($band === Band::Interactive
            ? 'agents.admission.interactive_cap'
            : 'agents.admission.scheduled_cap'));
    }

    private function perAgentCap(Band $band): int
    {
        return max(1, (int) config($band === Band::Interactive
            ? 'agents.admission.per_agent_interactive'
            : 'agents.admission.per_agent_scheduled'));
    }

    /** Outlives one turn ceiling so a crashed holder never wedges a slot. */
    private function slotTtl(): int
    {
        return (int) config('agents.limits.queued_wall_seconds', 1800) + 60;
    }
}
