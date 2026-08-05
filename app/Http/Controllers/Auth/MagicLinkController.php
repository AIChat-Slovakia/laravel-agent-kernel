<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\MagicLinkToken;
use App\Models\User;
use App\Services\MagicLinkService;
use App\Services\UserSignupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class MagicLinkController extends Controller
{
    /**
     * Mint + email a one-time sign-in link. Called via axios from the onboarding
     * entry screen (StepEntry.vue), so it returns JSON. A missing account is NOT
     * an error here — verify() find-or-creates on click, so the same flow handles
     * both sign-in and sign-up.
     */
    public function send(Request $request, MagicLinkService $service): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $service->send($data['email'], intent: 'onboarding');

        return response()->json(['ok' => true]);
    }

    public function verify(string $token, UserSignupService $signupService): RedirectResponse
    {
        $magicLink = MagicLinkToken::valid()->where('token', $token)->first();

        if (! $magicLink) {
            return redirect()->route('onboarding')->withErrors([
                'email' => 'This sign-in link is invalid or has expired.',
            ]);
        }

        $user = User::where('email', $magicLink->email)->first();

        // Clicking a link emailed to the address proves ownership, so a first-time
        // email gets a real (email-verified) account here and continues onboarding.
        if (! $user) {
            $user = $signupService->register(
                email: $magicLink->email,
                password: null,
                authProvider: 'magic_link',
                analyticsMethod: 'magic_link_signup',
                markOnboarded: false,
                verified: true,
            );
        }

        $magicLink->update(['used_at' => now()]);

        Auth::login($user);

        return $user->onboarded_at ? redirect('/employees') : redirect('/onboarding');
    }
}
