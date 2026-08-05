<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A tool that hands a file back to the user (ADR-0024 §40). After the tool's
 * result settles, AgentTurnRunner reads deliveredFile() and, when non-null,
 * emits a `file` event → the durable `file` block. The stored `path` is the
 * disk key (durable); the browser link is a short-lived signed URL re-minted
 * from that path on every read, so the download works even days later.
 */
interface DeliversFile
{
    /**
     * The file delivered by the most recent handle() call, or null if the call
     * delivered nothing.
     *
     * @return array{path: string, name: string, size: int}|null
     */
    public function deliveredFile(): ?array;
}
