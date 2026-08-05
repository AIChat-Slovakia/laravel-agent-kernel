<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One persisted turn of dashboard chat (user / assistant / system), so the
 * conversation survives a page reload. See {@see \App\Http\Controllers\EmployeeChatController}.
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property string $role
 * @property string $text
 * @property array<int, array<string, mixed>>|null $blocks
 * @property string|null $run_status streaming | complete | failed (ADR-0019)
 * @property string|null $failed_reason machine-readable cause; 'interrupted' = reaper-settled (ENG-592)
 * @property \Illuminate\Support\Carbon|null $cancel_requested_at stop requested by the user (ENG-596)
 * @property int $stream_seq
 * @property \Illuminate\Support\Carbon|null $streamed_at
 * @property string|null $gateway_session_id
 * @property string|null $gateway_run_id
 * @property string|null $gateway_message_id
 * @property \Illuminate\Support\Carbon|null $gateway_timestamp
 * @property string $source
 * @property array<string, mixed>|null $sync_metadata
 */
final class ChatMessage extends Model
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'ai_employee_id',
        'chat_conversation_id',
        'role',
        'text',
        'blocks',
        'run_status',
        'failed_reason',
        'cancel_requested_at',
        'stream_seq',
        'streamed_at',
        'gateway_session_id',
        'gateway_run_id',
        'gateway_message_id',
        'gateway_timestamp',
        'source',
        'sync_metadata',
    ];

    /** How long a `streaming` row is trusted before it's treated as a stale (crashed) producer. */
    public const STREAMING_STALE_SECONDS = 180;

    /**
     * Reasons a turn settled having produced nothing at all — the three ways
     * Option A (ADR-0041 §G) can end a turn with no answer: the reaper's two
     * clauses (`interrupted` = producer died mid-stream, `abandoned` = no worker
     * ever took the queued row) and `dispatch-failed` = the enqueue itself threw.
     *
     * They are grouped because every reader treats them alike: the row stays in
     * the thread even though it is empty (it is the only explanation the user
     * gets for a message that went unanswered) and it carries a Retry.
     */
    public const UNDELIVERED_REASONS = ['interrupted', 'abandoned', 'dispatch-failed'];

    /**
     * How long a `queued`/`waiting` row is left alone before the reaper calls it
     * abandoned: the admission wait budget plus the queued wall clock, plus a
     * margin so a turn still inside its retry window is never reaped.
     *
     * One definition, two readers — {@see \App\Console\Commands\ReapStaleTurns}
     * decides when to settle such a row, and
     * {@see \App\Services\Runtime\RuntimeCapacityProbe} decides how long to keep
     * counting it as live. If they disagreed, the probe would count rows the
     * reaper has already given up on (or stop counting ones it hasn't).
     */
    public static function abandonedAfterSeconds(): int
    {
        return (int) config('agents.locks.queue_wait_seconds', 5400)
            + (int) config('agents.limits.queued_wall_seconds', 1800)
            + 300;
    }

    protected function casts(): array
    {
        return [
            'gateway_timestamp' => 'datetime',
            'streamed_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'blocks' => 'array',
            'sync_metadata' => 'array',
        ];
    }

    /** True while this turn is still being produced server-side and not yet stale (ADR-0019). */
    public function isStreaming(): bool
    {
        return $this->run_status === 'streaming'
            && $this->streamed_at !== null
            && $this->streamed_at->gt(now()->subSeconds(self::STREAMING_STALE_SECONDS));
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }

    /** @return BelongsTo<ChatConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }
}
