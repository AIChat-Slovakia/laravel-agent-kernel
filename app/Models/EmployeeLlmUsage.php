<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $ai_employee_id
 * @property string $total_cost
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $call_count
 * @property string $usage_limit
 * @property string $last_debited_cost_usd
 * @property string $current_period_cost_usd
 * @property \Illuminate\Support\Carbon|null $current_period_started_at
 * @property \Illuminate\Support\Carbon|null $synced_at
 */
final class EmployeeLlmUsage extends Model
{
    protected $table = 'employee_llm_usage';

    protected $primaryKey = 'ai_employee_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'ai_employee_id',
        'total_cost',
        'last_debited_cost_usd',
        'current_period_cost_usd',
        'current_period_started_at',
        'input_tokens',
        'output_tokens',
        'call_count',
        'last_reported_input_tokens',
        'last_reported_output_tokens',
        'usage_limit',
        'synced_at',
        'notified_50pct_at',
        'limit_reached_at',
        'period_started_at',
    ];

    protected function casts(): array
    {
        return [
            'total_cost' => 'decimal:4',
            'last_debited_cost_usd' => 'decimal:6',
            'current_period_cost_usd' => 'decimal:6',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'call_count' => 'integer',
            'last_reported_input_tokens' => 'integer',
            'last_reported_output_tokens' => 'integer',
            'usage_limit' => 'decimal:2',
            'synced_at' => 'datetime',
            'notified_50pct_at' => 'datetime',
            'limit_reached_at' => 'datetime',
            'period_started_at' => 'datetime',
            'current_period_started_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'ai_employee_id');
    }

    public function usagePercent(): float
    {
        if ((float) $this->usage_limit <= 0) {
            return 0;
        }

        return round(((float) $this->total_cost / (float) $this->usage_limit) * 100, 1);
    }
}
