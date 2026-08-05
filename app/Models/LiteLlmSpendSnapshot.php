<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ai_employee_id
 * @property string $spend_usd
 * @property array<string, mixed>|null $raw_payload
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class LiteLlmSpendSnapshot extends Model
{
    use HasUuids;

    protected $table = 'litellm_spend_snapshots';

    public $timestamps = false;

    protected $fillable = [
        'ai_employee_id',
        'spend_usd',
        'raw_payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'spend_usd' => 'decimal:6',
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
