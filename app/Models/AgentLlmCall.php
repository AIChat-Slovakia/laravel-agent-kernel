<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One laravel-cohort turn's LLM interaction, for debugging (ENG-620). Prunable
 * side-table beside the turn timeline — not chat history. Full prompts/response
 * present only at `fidelity = full` (sampled or per-agent debug flag).
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property int|null $chat_message_id
 * @property string|null $run_id
 * @property string $model
 * @property int $call_count
 * @property string|null $finish_reason
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int $reasoning_tokens
 * @property int $latency_ms
 * @property string|null $system_prompt_hash
 * @property string $fidelity
 * @property array<int, mixed>|null $request_messages
 * @property string|null $response_summary
 * @property string|null $response_body
 */
final class AgentLlmCall extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'call_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'latency_ms' => 'integer',
            'request_messages' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }
}
