<?php

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\ChatMessage;
use App\Queue\Lane;
use App\Queue\LaneRouter;
use App\Services\Agent\Band;
use Illuminate\Support\Facades\Queue;

/**
 * ENG-629: the two runtime-capacity signals the load/perf sizing identified, both
 * derived from state we already keep (no fpm status page, no external probe):
 *
 *  - {@see inflightChatTurns()} — live chat turns. Production moved to a queue
 *    worker in ADR-0041 §G, so a `streaming` row no longer occupies the web tier
 *    by itself; what does is the BROWSER's `chat/tail` request, which holds an
 *    fpm worker across the whole live window — `queued` and `waiting` included.
 *    So the count spans every non-terminal row, which is also the only reading
 *    that can cross the threshold: admission caps concurrent production at 7 + 6
 *    (ADR-0041 §C), below the warn level, while the queued tail is unbounded.
 *  - {@see queueDepth()} — pending AgentTurnJobs on the `agents` queue: the
 *    background-turn backlog that Horizon worker count has to keep up with.
 *
 * Consumed by {@see \App\Console\Commands\CheckRuntimeCapacity} for alerting and
 * available to the admin observability view.
 */
class RuntimeCapacityProbe
{
    /**
     * Both halves are bounded by the same staleness rules the rest of the app
     * uses, so a row nobody is waiting on stops counting: a `streaming` row is
     * trusted for {@see ChatMessage::STREAMING_STALE_SECONDS} after its last
     * write, and a `queued`/`waiting` row until the reaper's abandon budget
     * ({@see ChatMessage::abandonedAfterSeconds()}) runs out.
     */
    public function inflightChatTurns(): int
    {
        return ChatMessage::query()
            ->where('role', 'assistant')
            ->where(function ($q): void {
                $q->where(fn ($q) => $q
                    ->where('run_status', 'streaming')
                    ->where('streamed_at', '>=', now()->subSeconds(ChatMessage::STREAMING_STALE_SECONDS)))
                    ->orWhere(fn ($q) => $q
                        ->whereIn('run_status', ['queued', 'waiting'])
                        ->where('created_at', '>=', now()->subSeconds(ChatMessage::abandonedAfterSeconds())));
            })
            ->count();
    }

    /** Best-effort: a queue driver without size introspection reports 0 rather than throwing. */
    public function queueDepth(): int
    {
        return $this->agentsDepth();
    }

    /**
     * The Agents lane spans TWO band queues under one supervisor (ADR-0041 §C.3):
     * `agents-interactive` + `agents-scheduled`. Sum both so the backlog signal is
     * never blind to whichever band a turn landed on (the single `agents` queue is
     * empty post-cutover).
     */
    private function agentsDepth(): int
    {
        $connection = (string) config('queue.agents_connection', 'agents');
        $total = 0;
        foreach (Band::cases() as $band) {
            $total += $this->sizeOf($connection, 'agents-'.$band->value);
        }

        return $total;
    }

    /**
     * Pending depth per lane (ADR-0041 §E): read each lane's real (connection,
     * queue) through the one router, so the per-lane monitoring never drifts
     * from the routing.
     *
     * @return array<string, int> lane value => pending job count
     */
    public function laneDepths(): array
    {
        $router = new LaneRouter;
        $depths = [];
        foreach (Lane::cases() as $lane) {
            // The Agents lane spans two band queues; the router can only name one
            // of them (the scheduled default), so sum both or the depth goes blind
            // to whichever band a turn actually landed on.
            $depths[$lane->value] = $lane === Lane::Agents
                ? $this->agentsDepth()
                : $this->sizeOf($router->connection($lane), $router->queue($lane));
        }

        return $depths;
    }

    /**
     * Depth of the demoted `default` catch-all (ADR-0041 §A/§E): it should
     * always be empty — a non-zero value is an unlaned-job bug (a job that
     * escaped the CI arch guard), a monitored signal, not a capacity one.
     */
    public function defaultQueueDepth(): int
    {
        return $this->sizeOf((string) config('queue.default', 'redis'), 'default');
    }

    private function sizeOf(string $connection, string $queue): int
    {
        try {
            return Queue::connection($connection)->size($queue);
        } catch (\Throwable) {
            return 0;
        }
    }
}
