<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\ChatConversation;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;

/**
 * The conversation window (ADR-0024 §10): last 15 turns verbatim — or the
 * 60k-token budget, whichever bites first — with everything older living on
 * as the rolling summary. Replayed turns carry final text only (tool
 * results/reasoning never re-enter context). Net-new capability: the VM
 * strips memory on every boot; durable facts belong in the KB, this is
 * conversation continuity only.
 */
final class ConversationMemory
{
    public const WINDOW_TURNS = 15;

    /** ~60k tokens at the chars/4 heuristic. */
    public const WINDOW_MAX_CHARS = 240_000;

    /** ≤2k tokens ≈ 8k chars (PRD Pinned defaults). */
    public const SUMMARY_MAX_CHARS = 8_000;

    /**
     * @return array{messages: list<Message>, evicted: bool, evictedThroughId: int|null}
     */
    public function window(ChatConversation $conversation): array
    {
        $rows = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->where(function ($query): void {
                $query->whereNull('run_status')->orWhere('run_status', 'complete');
            })
            ->orderByDesc('id')
            ->limit(self::WINDOW_TURNS * 2)
            ->get();

        // Newest-first: keep rows until either budget bites.
        $kept = [];
        $chars = 0;
        foreach ($rows as $row) {
            $text = trim((string) $row->text);
            if ($text === '') {
                continue;
            }
            if ($kept !== [] && $chars + strlen($text) > self::WINDOW_MAX_CHARS) {
                break;
            }
            $chars += strlen($text);
            $kept[] = $row;
        }
        $kept = array_reverse($kept);

        $oldestKeptId = $kept === [] ? null : $kept[0]->id;
        $evictedThroughId = $oldestKeptId === null
            ? null
            : $conversation->messages()
                ->whereIn('role', ['user', 'assistant'])
                ->where('id', '<', $oldestKeptId)
                ->max('id');

        $messages = [];
        $summary = trim((string) ($conversation->rolling_summary ?? ''));
        if ($summary !== '') {
            // The SDK message roles are user/assistant/tool — the summary
            // rides as a clearly-labeled user message ahead of the window.
            $messages[] = new UserMessage(
                "[Summary of the earlier conversation — older turns were archived]\n".$summary,
            );
        }
        foreach ($kept as $row) {
            $messages[] = $row->role === 'user'
                ? new UserMessage((string) $row->text)
                : new AssistantMessage((string) $row->text);
        }

        return [
            'messages' => $messages,
            // "Evicted" for the cost guard means: turns fell out of the window
            // that the summary does not cover yet.
            'evicted' => $evictedThroughId !== null
                && $evictedThroughId > (int) ($conversation->summarized_through_id ?? 0),
            'evictedThroughId' => $evictedThroughId,
        ];
    }
}
