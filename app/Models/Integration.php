<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ai_employee_id
 * @property IntegrationProvider $provider
 * @property string $auth_type
 * @property array<string, mixed>|null $credentials
 * @property bool $is_active
 * @property list<string>|null $disabled_actions
 * @property string|null $status
 * @property string|null $error_message
 * @property list<string>|null $scopes
 * @property string|null $external_account_id
 * @property string|null $external_account_name
 * @property string|null $selected_mailbox
 * @property \Illuminate\Support\Carbon|null $last_validated_at
 * @property \Illuminate\Support\Carbon|null $token_expires_at
 * @property \Illuminate\Support\Carbon|null $connected_at
 * @property \Illuminate\Support\Carbon|null $last_seen_webhook_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read string $masked_credential
 * @property-read bool $is_expired
 * @property-read AiEmployee $aiEmployee
 */
final class Integration extends Model
{
    use HasUuids;

    protected $fillable = [
        'ai_employee_id',
        'provider',
        'auth_type',
        'credentials',
        'is_active',
        'disabled_actions',
        'status',
        'error_message',
        'scopes',
        'external_account_id',
        'external_account_name',
        'selected_mailbox',
        'last_validated_at',
        'token_expires_at',
        'connected_at',
        'last_seen_webhook_at',
    ];

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_SCOPE_MISSING = 'scope_missing';

    public const STATUS_AUTO_SELECT_FAILED = 'auto_select_failed';

    public const STATUS_ERROR = 'error';

    public const ERROR_STATUSES = [
        self::STATUS_SCOPE_MISSING,
        self::STATUS_AUTO_SELECT_FAILED,
        self::STATUS_ERROR,
    ];

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
            'disabled_actions' => 'array',
            'scopes' => 'array',
            'last_validated_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_seen_webhook_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiEmployee, $this> */
    public function aiEmployee(): BelongsTo
    {
        return $this->belongsTo(AiEmployee::class);
    }

    /**
     * The canonical "usable integration" predicate: active AND status=connected.
     * An integration can be is_active=true while status=error (e.g. a later
     * token-refresh failure), so both conditions are required. Use this scope
     * everywhere instead of hand-rolling is_active / status filters.
     *
     * @param  Builder<Integration>  $query
     * @return Builder<Integration>
     */
    public function scopeConnected(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('status', self::STATUS_CONNECTED);
    }

    /** Row-level counterpart to scopeConnected(). */
    public function isConnected(): bool
    {
        return $this->is_active && $this->status === self::STATUS_CONNECTED;
    }

    public function getMaskedCredentialAttribute(): string
    {
        $creds = $this->credentials;

        if (! $creds) {
            return '••••••••';
        }

        $key = $creds['api_key'] ?? $creds['access_token'] ?? null;

        if (! $key || strlen($key) <= 8) {
            return '••••••••';
        }

        return substr($key, 0, 5).'...'.substr($key, -4);
    }

    public function getIsExpiredAttribute(): bool
    {
        if (! $this->token_expires_at) {
            return false;
        }

        return $this->token_expires_at->isPast();
    }

    public function isOAuth(): bool
    {
        return $this->auth_type === 'oauth';
    }

    public function isApiKey(): bool
    {
        return $this->auth_type === 'api_key';
    }

    public function needsRefresh(): bool
    {
        if (! $this->isOAuth() || ! $this->token_expires_at) {
            return false;
        }

        return $this->token_expires_at->subMinutes(5)->isPast();
    }

    public function hasError(): bool
    {
        return in_array($this->status, self::ERROR_STATUSES, true);
    }

    /**
     * True only when the IdP did not grant the required scopes — OAuth itself did not
     * succeed. Distinct from hasError(), which also includes auto_select_failed (OAuth
     * succeeded, property selection failed). Callers that gate user-facing "connect
     * succeeded?" signals should use this instead.
     */
    public function isScopeMissing(): bool
    {
        return $this->status === self::STATUS_SCOPE_MISSING;
    }
}
