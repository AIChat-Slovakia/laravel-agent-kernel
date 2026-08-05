<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendLoopsEmailJob;
use App\Models\MagicLinkToken;
use Illuminate\Support\Str;

final class MagicLinkService
{
    /**
     * Mint a one-time sign-in token and email it to the user. 15-minute expiry.
     */
    public function send(string $email, ?string $intent = null): void
    {
        $token = Str::random(64);

        MagicLinkToken::create([
            'email' => $email,
            'token' => $token,
            'intent' => $intent,
            'expires_at' => now()->addMinutes(15),
        ]);

        $url = route('magic-link.verify', ['token' => $token]);

        SendLoopsEmailJob::dispatch(
            receiverEmail: $email,
            emailContent: '<p>Click the link below to sign in to your Selzee account.</p><p><a href="'.$url.'">Sign in to Selzee</a></p><p>This link will expire in 15 minutes.</p>',
            subjectLine: 'Sign in to Selzee',
        );
    }
}
