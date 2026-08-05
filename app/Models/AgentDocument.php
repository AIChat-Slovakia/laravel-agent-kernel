<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardsEmployeeTenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A whole-file markdown KB document (ADR-0024 §19, ADR-0027) on the primary DB —
 * the server-side successor of the VM's workspace/knowledge-base/** files. One
 * row per file: `slug` is the filename-ish identity (unique per employee),
 * `body` the full markdown. Keyword search is served by an InnoDB FULLTEXT
 * index (title, body); there is no embedding (ADR-0027 dropped semantic search).
 *
 * Tenant isolation: reach rows via
 * AiEmployee::agentDocuments(), never AgentDocument::query().
 *
 * @property int $id
 * @property string $employee_id
 * @property string $slug
 * @property string $title
 * @property string $body
 */
final class AgentDocument extends Model
{
    use GuardsEmployeeTenancy;

    protected $fillable = [
        'employee_id',
        'slug',
        'title',
        'body',
    ];

    /** @return BelongsTo<AiEmployee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }
}
