<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiKeyProvider;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $user_id
 * @property ApiKeyProvider $provider
 * @property string $key
 * @property bool $is_valid
 * @property \Illuminate\Support\Carbon|null $last_validated_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read string $masked_key
 * @property-read User $user
 */
final class ApiKey extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'provider',
        'key',
        'is_valid',
        'last_validated_at',
    ];

    protected function casts(): array
    {
        return [
            'provider' => ApiKeyProvider::class,
            'key' => 'encrypted',
            'is_valid' => 'boolean',
            'last_validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Return masked version of the key (e.g., sk-...xxxx)
     */
    public function getMaskedKeyAttribute(): string
    {
        $raw = $this->key;
        if (strlen($raw) <= 8) {
            return '••••••••';
        }

        return substr($raw, 0, 5).'...'.substr($raw, -4);
    }
}
