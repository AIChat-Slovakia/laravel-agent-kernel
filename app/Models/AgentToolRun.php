<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The full detail of one tool call (ENG-620): raw args + raw result, keyed to
 * the tool block by `block_id`. Prunable side-table — the counterpart of the
 * slim `entities` kept in the turn's blocks.
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property int|null $chat_message_id
 * @property string|null $run_id
 * @property string $block_id
 * @property string $tool_name
 * @property string $status
 * @property int $latency_ms
 * @property array<string, mixed>|null $args
 * @property mixed $result
 */
final class AgentToolRun extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'latency_ms' => 'integer',
            'args' => 'array',
            'result' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }
}
