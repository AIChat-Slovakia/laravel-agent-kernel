<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Jobs\AgentTurnJob;
use App\Models\ChatConversation;
use App\Models\CronJob;

/**
 * Turns a due (or manually-run) `CronJob` row into a background agent turn
 * (ENG-616).
 *
 * Every firing of a job reuses ONE conversation — a visible, "scheduled"-badged
 * thread the owner sees in the chat rail and can reply in (ENG-617). That choice
 * matters: a scheduled turn that ran into a hidden thread is a turn nobody can
 * inspect when it goes wrong, and scheduled turns are precisely the ones nobody is
 * watching live.
 *
 * The turn itself is an {@see AgentTurnJob} with origin `cron`, so it is overlap-safe
 * through the same per-agent background lock as chat and produces the same durable
 * records.
 *
 * This is the single fire-time seam both the scheduled sweep and a manual "run now"
 * pass through — if you need to intercept or reroute a firing (say, to run
 * deterministic code instead of a turn for certain job kinds), do it here rather
 * than at the two call sites.
 */
final class ScheduledTurnDispatcher
{
    /**
     * Fire a due occurrence. Idempotency is keyed to the scheduled tick
     * (`next_run_at`), so re-running the minute sweep collapses to one turn per
     * occurrence while the job is still pending.
     */
    public function dispatchDue(CronJob $job): void
    {
        $next = $job->next_run_at;
        $tick = $next !== null ? $next->timestamp : now()->timestamp;
        $this->dispatch($job, "cron:{$job->id}:{$tick}");
    }

    /**
     * Fire immediately on explicit request (the cron `run` action). Keyed to the
     * wall clock so a manual run is never collapsed against a scheduled tick.
     */
    public function dispatchNow(CronJob $job): void
    {
        $this->dispatch($job, "cron-run:{$job->id}:".now()->timestamp);
    }

    private function dispatch(CronJob $job, string $idempotencyKey): void
    {
        // One thread per job, reused across firings. Keyed on the job so a rename
        // still lands in the same conversation; the title tracks the job name.
        $conversation = ChatConversation::firstOrCreate(
            [
                'ai_employee_id' => $job->ai_employee_id,
                'cron_job_id' => $job->id,
            ],
            [
                'session_key' => "scheduled:{$job->id}",
                'title' => $job->name,
                'source' => 'scheduled',
            ],
        );

        if ($conversation->title !== $job->name) {
            $conversation->forceFill(['title' => $job->name])->save();
        }

        AgentTurnJob::dispatch(
            employeeId: $job->ai_employee_id,
            conversationId: $conversation->id,
            prompt: $job->payload_text,
            origin: 'cron',
            idempotencyKey: $idempotencyKey,
            band: Band::Scheduled,
        );
    }

}
