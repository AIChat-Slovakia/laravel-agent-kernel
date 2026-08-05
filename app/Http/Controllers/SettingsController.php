<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $apiKeys = $user->apiKeys->map(fn ($k) => [
            'provider' => $k->provider,
            'masked_key' => $k->masked_key,
            'is_valid' => $k->is_valid,
            'last_validated_at' => $k->last_validated_at?->toISOString(),
        ]);

        return Inertia::render('Settings/Index', [
            'settings' => $user->settings ?? [
                'default_model' => 'gpt-4.1',
                'notifications' => [
                    'email_on_deploy' => true,
                    'email_on_error' => true,
                    'email_on_health_change' => false,
                ],
            ],
            'apiKeys' => $apiKeys,
            // Account section (folded in from the old Profile page).
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => session('status'),
            'hasPassword' => $user->password !== null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'default_model' => ['required', 'string', 'in:gpt-4.1,gpt-4o,claude-sonnet-4,claude-opus-4'],
            'notifications.email_on_deploy' => ['boolean'],
            'notifications.email_on_error' => ['boolean'],
            'notifications.email_on_health_change' => ['boolean'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $user->update([
            'settings' => $validated,
        ]);

        return back()->with('success', 'Settings saved.');
    }
}
