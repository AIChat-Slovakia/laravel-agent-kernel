<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One per-agent editable workspace file (ADR-0024 §15/§16): soul, identity,
 * user, memory. Bodies are stored VERBATIM — agent-written content is never
 * template-substituted after seed (prompt-injection hygiene, ADR §5).
 *
 * @property int $id
 * @property string $ai_employee_id
 * @property string $name soul|identity|user|memory
 * @property string $body
 * @property string $updated_by agent|platform|user
 */
final class EmployeeWorkspaceFile extends Model
{
    /** The editable per-agent files. MEMORY has no template — starts empty (ADR §10). */
    public const NAMES = ['soul', 'identity', 'user', 'memory'];

    /** Hard per-file size cap (PRD Pinned defaults / ADR §5). */
    public const MAX_BYTES = 64 * 1024;

    protected $fillable = [
        'ai_employee_id',
        'name',
        'body',
        'updated_by',
    ];

    /** @return BelongsTo<AiEmployee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'ai_employee_id');
    }
}
