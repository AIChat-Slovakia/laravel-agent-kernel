<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Lets a tool report a LOGICAL failure that didn't throw (ADR-0024 §43).
 *
 * A tool row goes red purely on whether the call threw ({@see
 * \App\Services\Agent\AgentTurnRunner::emitToolEnd}). But some tools catch
 * their own failure and RETURN it as data — e.g. an explicit sync whose target
 * rejected the write comes back as `{status:"error"}`, not an exception. Such a
 * tool implements this so the runtime reds the row instead of the tool having
 * to bake the word "failed" into a chat label.
 *
 * The convention this enables: a failure is a STATUS (a red row), never display
 * text; and a tool whose primary job succeeded but whose background side-effect
 * failed (e.g. kb_append's best-effort mirror) does NOT implement this — it
 * stays green, and the side-effect failure is logged, never shown.
 */
interface ReportsFailure
{
    /**
     * True when this decoded tool result represents a failure of the tool's own
     * job — the row should render unsuccessful (red).
     *
     * @param  array<string, mixed>  $result  the tool's full decoded result
     */
    public function failed(array $result): bool;
}
