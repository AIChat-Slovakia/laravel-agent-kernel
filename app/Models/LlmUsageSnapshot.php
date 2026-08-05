<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $ai_employee_id
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $call_count
 * @property string $total_cost
 * @property array<int, mixed> $raw_payload
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class LlmUsageSnapshot extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'ai_employee_id',
        'input_tokens',
        'output_tokens',
        'call_count',
        'total_cost',
        'raw_payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'call_count' => 'integer',
            'total_cost' => 'decimal:4',
            'raw_payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'ai_employee_id');
    }
}
