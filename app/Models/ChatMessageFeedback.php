<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's thumbs up / down verdict on a settled assistant turn, with an
 * optional issue type + free-text detail. Stored per agent (ai_employee_id).
 * See {@see \App\Http\Controllers\EmployeeChatController::feedback()}.
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property int $chat_message_id
 * @property int|null $chat_conversation_id
 * @property int|null $user_id
 * @property string $sentiment positive | negative
 * @property string|null $issue_type
 * @property string|null $details
 */
final class ChatMessageFeedback extends Model
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasFactory;

    protected $table = 'chat_message_feedback';

    protected $fillable = [
        'ai_employee_id',
        'chat_message_id',
        'chat_conversation_id',
        'user_id',
        'sentiment',
        'issue_type',
        'details',
    ];

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }

    /** @return BelongsTo<ChatMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
