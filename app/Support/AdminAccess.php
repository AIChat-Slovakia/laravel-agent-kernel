<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Lab404\Impersonate\Services\ImpersonateManager;

/**
 * Resolves the *real* actor behind a request for admin-gating purposes.
 *
 * lab404/laravel-impersonate swaps the authenticated guard user to the target
 * when an admin impersonates someone, so `$request->user()->is_admin` reflects
 * the impersonated (non-admin) user. That would hide the admin panel, topup,
 * and every `admin/*` route the moment an admin starts impersonating.
 *
 * This restores admin-panel access during impersonation by falling back to the
 * impersonator (whose id lab404 keeps in the session) when one is active. It is
 * deliberately scoped to admin-panel gating only — it does NOT touch resource
 * policies or the paywall bypass, so the impersonation view otherwise still
 * reflects exactly what the target user sees.
 */
final class AdminAccess
{
    /**
     * The user whose admin authority applies to this request: the original
     * impersonator when impersonating, otherwise the current guard user.
     */
    public static function actor(?User $current): ?User
    {
        $manager = app(ImpersonateManager::class);

        if ($manager->isImpersonating()) {
            $impersonator = User::find($manager->getImpersonatorId());

            if ($impersonator instanceof User) {
                return $impersonator;
            }
        }

        return $current;
    }

    /**
     * Whether the real actor behind this request is an admin — true for an
     * admin who is currently impersonating a regular user.
     */
    public static function isAdmin(?User $current): bool
    {
        return (bool) self::actor($current)?->is_admin;
    }
}
