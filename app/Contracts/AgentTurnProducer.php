<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\AiEmployee;

/**
 * The producer seam for one streamed assistant chat turn (ADR-0024 §45).
 *
 * ChatTurnRunner consumes this interface only; which producer runs a turn is a
 * per-employee container decision (legacy VM gateway today, the Laravel-native
 * SDK loop for `runtime = laravel` employees from R2). The event vocabulary
 * below is FROZEN — it is the contract the block reducer, the SSE forwarder,
 * and the Chat.vue client-side reducer are all written against. New producers
 * must emit exactly these shapes; new event types require an ADR amendment.
 *
 * Events passed to $onEvent (each carries a `type`):
 *
 *   ['type' => 'run',          'id' => string]
 *       Internal run marker (chatcmpl_… id), emitted once as early as
 *       possible. Stamped on both turn rows for reconciler joins; never a
 *       block, never forwarded to the browser.
 *
 *   ['type' => 'text',         'delta' => string]
 *       Answer/narration text delta.
 *
 *   ['type' => 'thinking',     'delta' => string]
 *       Reasoning text delta.
 *
 *   ['type' => 'thinking_end']
 *       Closes the current reasoning block.
 *
 *   ['type' => 'tool_start',   'id' => string, 'name' => string,
 *                              'query' => ?string]
 *       A tool invocation began. `id` pairs it with its tool_end; `query` is
 *       an optional human-readable argument summary.
 *
 *   ['type' => 'tool_end',     'id' => string, 'status' => string,
 *                              'query' => ?string, 'entities' => array]
 *       The invocation settled. `status` is e.g. 'ok'|'error'|'denied';
 *       `entities` is the slimmed, presentation-ready result payload
 *       (per-tool presenters, ADR-0024 §43 — caps: ≤20 entities, ≤2KB each).
 *
 *   ['type' => 'file',         'id' => string, 'name' => string,
 *                              'size' => int, 'path' => string, 'url' => string]
 *       A tool delivered a file to the user (ADR-0024 §40, amended vocab). `path`
 *       is the durable storage key; `url` is a short-lived signed download link
 *       re-minted from `path` whenever the timeline is read back. Becomes the
 *       fifth block kind (`file`).
 */
interface AgentTurnProducer
{
    /**
     * Produce one streamed chat turn for the employee, invoking $onEvent for
     * each event as it arrives, and return the full assembled answer text
     * (concatenated `text` deltas only).
     *
     * If $onEvent throws (e.g. the browser sink disconnected), streaming
     * stops and whatever text was assembled so far is returned. Implementations
     * throw \RuntimeException with a user-appropriate message before the first
     * event on transport/producer failure.
     *
     * @param  array{sessionKey?: string, model?: string, system?: string, images?: list<string>, limits_profile?: string}  $opts
     * @param  callable(array<string, mixed>): void  $onEvent
     */
    public function chatStream(AiEmployee $employee, string $message, array $opts, callable $onEvent): string;
}
