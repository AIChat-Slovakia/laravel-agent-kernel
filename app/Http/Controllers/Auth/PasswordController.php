<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

final class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        // Passwordless accounts (Slack / magic-link / Shopify signups) have a
        // null password, so there is nothing to confirm — this is a "set
        // password" action rather than a "change password" one. Only require
        // (and verify) the current password when the user actually has one.
        $validated = $request->validate([
            'current_password' => $user->password === null
                ? ['nullable']
                : ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back();
    }
}
