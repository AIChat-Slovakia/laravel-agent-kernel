<?php

declare(strict_types=1);

namespace App\Services\Agent\Admission;

use Illuminate\Contracts\Cache\Lock;
use Throwable;

/**
 * The two slot locks a turn holds while it runs (ADR-0041 §C): the per-agent
 * band slot and the global band slot. The worker MUST release() the permit when
 * the turn settles (finally); each underlying lock also carries a TTL backstop
 * so a SIGKILLed worker can never wedge a slot for longer than one turn ceiling.
 *
 * release() is idempotent and swallow-and-continues, so a half-released permit
 * never throws out of a finally block.
 */
final class Permit
{
    /** @param  list<Lock>  $locks */
    public function __construct(private array $locks) {}

    public function release(): void
    {
        foreach ($this->locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable) {
                // A lock already released (or whose TTL expired) must not throw
                // out of the worker's finally — the slot is free either way.
            }
        }
        $this->locks = [];
    }
}
