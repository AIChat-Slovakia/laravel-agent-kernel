<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chat conversation ("thread") with an agent. Each has its own gateway
 * session ({@see $session_key}) so context stays isolated per thread.
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property string $title
 * @property string $session_key
 * @property string $source
 * @property string|null $cron_job_id
 * @property string|null $message_provider
 * @property string|null $trigger
 * @property string|null $gateway_session_id
 * @property string|null $gateway_session_key
 * @property string|null $gateway_run_id
 * @property \Illuminate\Support\Carbon|null $last_activity_at
 * @property \Illuminate\Support\Carbon|null $synced_at
 * @property bool $is_synced
 * @property bool $is_read_only
 * @property array<string, mixed>|null $sync_metadata
 * @property string|null $rolling_summary
 * @property int|null $summarized_through_id
 * @property array<string, mixed>|null $goal_state
 */
final class ChatConversation extends Model
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'ai_employee_id',
        'title',
        'session_key',
        'source',
        'cron_job_id',
        'message_provider',
        'trigger',
        'gateway_session_id',
        'gateway_session_key',
        'gateway_run_id',
        'last_activity_at',
        'synced_at',
        'is_synced',
        'is_read_only',
        'sync_metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_activity_at' => 'datetime',
            'synced_at' => 'datetime',
            'is_synced' => 'boolean',
            'is_read_only' => 'boolean',
            'sync_metadata' => 'array',
            'goal_state' => 'array',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }

    /** @return BelongsTo<CronJob, $this> */
    public function cronJob(): BelongsTo
    {
        return $this->belongsTo(CronJob::class);
    }

    /** @return HasMany<ChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }
}
