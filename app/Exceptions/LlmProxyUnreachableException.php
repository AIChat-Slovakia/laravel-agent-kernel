<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * The LiteLLM proxy never answered — a connect or read timeout, rather than a
 * reply we could not use (ENG-999).
 *
 * A named type instead of the bare `RuntimeException` this used to throw, because
 * {@see \App\Services\LlmProxyService::complete()} has to tell **"the call did not
 * happen"** apart from **"the call happened and the reply was unusable"**. Only the
 * first is unconditionally safe to re-ask: a non-2xx may be a rejected parameter
 * that will be rejected identically, and a mid-stream error arrives after the
 * upstream has already generated (and billed) tokens.
 *
 * The message is byte-identical to the string this path threw before, so anything
 * reading it — a tracker row, a log line — reads exactly what it read yesterday.
 * {@see onAttempt()} is the one exception, and only once the run has actually spent
 * more than one attempt.
 *
 * ⚠️ **The wrapped `ConnectionException` rides along as `previous` on purpose, and
 * it is load-bearing, not decorative.** The queue's central transient classifier
 * ({@see \App\Queue\Reliable::isTransient()}) walks the cause chain (ENG-1003), so
 * this is the only thing keeping the single most transient failure there is from
 * classifying as **poison** and being dead-lettered. Dropping it fails silently in
 * exactly the direction that disables the classifier, which is why
 * {@see \Tests\Unit\Queue\TransientClassificationSeamsTest} drives this service and
 * asserts the queue's answer rather than trusting the wrap.
 */
final class LlmProxyUnreachableException extends RuntimeException
{
    public function __construct(
        private readonly ConnectionException $cause,
        int $attempt = 1,
        int $attempts = 1,
    ) {
        parent::__construct(
            'LLM proxy unreachable'
                .($attempts > 1 ? " on attempt {$attempt} of {$attempts}" : '')
                .': '.$cause->getMessage(),
            0,
            $cause,
        );
    }

    /**
     * The same transport failure, restated as the attempt it died on.
     *
     * Worth the extra class because the message is the ONLY part of this failure an
     * operator can currently see: `RunInsightSynthesis::failed()` writes it into the
     * tracker row, and prod log ingestion is dark. "on attempt 2 of 2" is the
     * difference between one unlucky stall and a proxy that was unreachable for the
     * whole run — which is the difference between ignoring it and paging someone.
     */
    public function onAttempt(int $attempt, int $of): self
    {
        return new self($this->cause, $attempt, $of);
    }
}
