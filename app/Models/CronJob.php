<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ai_employee_id
 * @property string $name
 * @property string $schedule_kind
 * @property string $schedule_expr
 * @property string|null $schedule_tz
 * @property string $session_target
 * @property string $payload_kind
 * @property string $payload_text
 * @property string|null $delivery_mode
 * @property string|null $delivery_channel
 * @property string|null $delivery_to
 * @property bool $enabled
 * @property \Illuminate\Support\Carbon|null $next_run_at
 * @property array<string, mixed>|null $raw_response
 * @property string|null $default_schedule_kind
 * @property string|null $default_schedule_expr
 * @property string|null $default_schedule_tz
 * @property string|null $pending_action
 * @property string|null $sync_error
 */
final class CronJob extends Model
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'ai_employee_id',
        'name',
        'schedule_kind',
        'schedule_expr',
        'schedule_tz',
        'session_target',
        'payload_kind',
        'payload_text',
        'delivery_mode',
        'delivery_channel',
        'delivery_to',
        'enabled',
        'next_run_at',
        'raw_response',
        'default_schedule_kind',
        'default_schedule_expr',
        'default_schedule_tz',
        'pending_action',
        'sync_error',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'next_run_at' => 'datetime',
            'raw_response' => 'array',
        ];
    }

    /**
     * Has the user changed this job's schedule away from its default? True once a
     * schedule snapshot exists; gates "Reset to default". Independent of the
     * paused/enabled state — pausing a job does NOT make it customized.
     */
    public function isCustomized(): bool
    {
        return $this->default_schedule_expr !== null;
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }
}
