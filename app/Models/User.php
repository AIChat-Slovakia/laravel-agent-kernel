<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Cashier\Billable;

/**
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $how_found
 * @property array<string, mixed>|null $onboarding_progress
 * @property array<string, mixed>|null $onboarding_survey
 * @property array<string, mixed>|null $settings
 */
class User extends Authenticatable // implements MustVerifyEmail — re-enable once DNS propagates
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Billable, HasFactory, HasUuids, Impersonate, Notifiable;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'phone',
        'how_found',
        'email',
        'password',
        'settings',
        'last_credit_alert_threshold',
        'migrated_to_credits_at',
        'onboarded_at',
        'dashboard_tour_seen_at',
        'dashboard_todo_dismissed_at',
        'get_started_at',
        'auto_provisioned',
        'is_admin',
        'privileged',
        'shopify_domain',
        'auth_provider',
        'auth_provider_id',
        'onboarding_survey',
        'onboarding_progress',
        'brand_name',
        'brand_url',
        'timezone',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'onboarded_at' => 'datetime',
            'dashboard_tour_seen_at' => 'datetime',
            'dashboard_todo_dismissed_at' => 'datetime',
            'get_started_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'last_credit_alert_threshold' => 'integer',
            'migrated_to_credits_at' => 'datetime',
            'is_admin' => 'boolean',
            'privileged' => 'boolean',
            'auto_provisioned' => 'boolean',
            'onboarding_survey' => 'array',
            'onboarding_progress' => 'array',
            // Not fillable on purpose — written only by the signup Telegram jobs
            // via forceFill/saveQuietly. Cast so MySQL's string bigint arrives as
            // the int that editMessageText needs.
            'signup_telegram_message_id' => 'integer',
        ];
    }

    /** @return HasMany<AiEmployee, $this> */
    public function aiEmployees(): HasMany
    {
        return $this->hasMany(AiEmployee::class);
    }

    /** @return HasMany<ApiKey, $this> */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    public function hasValidApiKey(?string $provider = null): bool
    {
        $query = $this->apiKeys()->where('is_valid', true);

        if ($provider) {
            $query->where('provider', $provider);
        }

        return $query->exists();
    }

    /** @return array<int, string> */
    public function availableProviders(): array
    {
        /** @var array<int, string> */
        return $this->apiKeys()
            ->where('is_valid', true)
            ->pluck('provider')
            ->map(fn ($provider) => $provider->value)
            ->toArray();
    }

    /** @return HasMany<UserSlackWorkspace, $this> */
    public function slackWorkspaces(): HasMany
    {
        return $this->hasMany(UserSlackWorkspace::class);
    }

    /** @return HasMany<MetaInstallation, $this> */
    public function metaInstallations(): HasMany
    {
        return $this->hasMany(MetaInstallation::class);
    }

    /** @return HasMany<TikTokInstallation, $this> */
    public function tiktokInstallations(): HasMany
    {
        return $this->hasMany(TikTokInstallation::class);
    }

    /** @return HasMany<KlaviyoInstallation, $this> */
    public function klaviyoInstallations(): HasMany
    {
        return $this->hasMany(KlaviyoInstallation::class);
    }

    /** @return HasMany<NotionInstallation, $this> */
    public function notionInstallations(): HasMany
    {
        return $this->hasMany(NotionInstallation::class);
    }

    /** @return HasMany<GoogleInstallation, $this> */
    public function googleInstallations(): HasMany
    {
        return $this->hasMany(GoogleInstallation::class);
    }

    /** @return HasMany<CreditTransaction, $this> */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    /** @return HasMany<OnboardingScan, $this> */
    public function onboardingScans(): HasMany
    {
        return $this->hasMany(OnboardingScan::class);
    }

    /** @return HasMany<OnboardingSuggestion, $this> */
    public function onboardingSuggestions(): HasMany
    {
        return $this->hasMany(OnboardingSuggestion::class);
    }

    /** @return HasMany<OnboardingAnswer, $this> */
    public function onboardingAnswers(): HasMany
    {
        return $this->hasMany(OnboardingAnswer::class);
    }

    public function getCreditBalanceAttribute(): int
    {
        return $this->creditTransactions()->latest()->value('balance_after') ?? 0;
    }

    public function isPrivileged(): bool
    {
        return (bool) ($this->is_admin || $this->privileged);
    }

    /**
     * Whether a sign-up email should auto-grant is_admin at user creation.
     * Read once during user creation; runtime admin checks read the column.
     */
    public static function shouldAutoAdmin(string $email): bool
    {
        return self::isAllowlistedAdminEmail($email);
    }

    /**
     * Whether an email is on the admin allow-list (config/admin.php → AUTO_ADMIN_EMAILS).
     *
     * Shared by sign-up auto-admin granting and the runtime impersonation gate so the
     * two can never diverge. Unlike the is_admin column, this can't drift — it's the
     * source of truth for "is this a real admin".
     */
    public static function isAllowlistedAdminEmail(string $email): bool
    {
        /** @var array<int, string> $allowed */
        $allowed = config('admin.auto_admin_emails', []);

        return in_array(strtolower($email), array_map('strtolower', $allowed), true);
    }

    /**
     * Whether this user may impersonate others.
     *
     * Deliberately stricter than the EnsureIsAdmin middleware (which only reads the
     * is_admin column): impersonation also requires the email to be on the allow-list,
     * so a manually-flipped is_admin column on a non-allow-listed account cannot
     * impersonate anyone.
     */
    public function canImpersonate(): bool
    {
        return $this->is_admin && self::isAllowlistedAdminEmail($this->email);
    }

    /**
     * Whether this user may be impersonated.
     *
     * Any account may be impersonated, including other admins and allow-listed
     * accounts — allow-listed admins may act as any other user. Self-impersonation
     * is still blocked, but by the controller/flag guard (`$admin->is($user)`),
     * not here. Every take is audit-logged in AdminAuditLog regardless of target.
     */
    public function canBeImpersonated(): bool
    {
        return true;
    }
}
