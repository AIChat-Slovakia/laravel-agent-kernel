<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin users directory — the entry point for impersonation.
 */
final class UserAdminController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $admin */
        $admin = $request->user();

        $term = trim((string) $request->query('q', ''));

        $users = User::query()
            ->when($term !== '', function ($query) use ($term): void {
                $like = '%'.$term.'%';
                $query->where(function ($q) use ($like): void {
                    $q->where('email', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('brand_name', 'like', $like);
                });
            })
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'brand_name' => $user->brand_name,
                'is_admin' => (bool) $user->is_admin,
                'created_at' => $user->created_at?->toIso8601String(),
                // Mirrors the controller-side guard so the button only shows
                // where the take route would actually succeed.
                'can_impersonate' => $admin->canImpersonate()
                    && ! $admin->is($user)
                    && $user->canBeImpersonated(),
            ]);

        return Inertia::render('Admin/Users', [
            'users' => $users,
            'filters' => ['q' => $term],
        ]);
    }
}
