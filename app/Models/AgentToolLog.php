<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AgentToolLog extends Model
{
    protected $fillable = [
        'ai_employee_id',
        'user_id',
        'tool_name',
        'action_name',
        'session_id',
        'request_id',
        'receipt_id',
        'method',
        'target_url',
        'status_code',
        'response_size',
        'duration_ms',
        'source_ip',
        'credentials_leaked',
        'error_message',
        'request_params',
        'response_body',
        'apify_run_id',
        'usage_total_usd',
        'charged_events',
    ];

    protected function casts(): array
    {
        return [
            'credentials_leaked' => 'boolean',
            'request_params' => 'array',
            'response_body' => 'array',
            'usage_total_usd' => 'decimal:6',
            'charged_events' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'receipt_id';
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'ai_employee_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
