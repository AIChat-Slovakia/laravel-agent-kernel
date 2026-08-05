<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\ShopifyAuthController;
use App\Http\Controllers\Auth\SigninController;
use App\Http\Controllers\Auth\SignupController;
use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::redirect('login', '/signin')
        ->name('login');

    // Signup now funnels everyone through the onboarding wizard, which owns
    // account creation (magic-link find-or-create + Slack). The standalone
    // email+password signup page is retired; keep the `signup` route name so
    // existing links (e.g. signin.blade) resolve, but 301 it to onboarding.
    Route::permanentRedirect('signup', '/onboarding')
        ->name('signup');

    Route::post('signup', [SignupController::class, 'register'])
        ->middleware('throttle:5,1')
        ->name('signup.register');

    // Unified sign-in: email + password, or email-only → magic link (legacy
    // passwordless accounts), or Slack via the auth.slack button.
    Route::get('signin', [SigninController::class, 'show'])
        ->middleware('throttle:20,1')
        ->name('signin');

    Route::post('signin', [SigninController::class, 'authenticate'])
        ->middleware('throttle:5,1')
        ->name('signin.authenticate');

    // Passwordless email sign-in / sign-up. The onboarding entry screen
    // (StepEntry.vue) POSTs an email here; the emailed link lands on verify,
    // which find-or-creates the account and continues onboarding.
    Route::post('magic-link', [MagicLinkController::class, 'send'])
        ->middleware('throttle:5,1')
        ->name('magic-link.send');

    Route::get('magic-link/{token}', [MagicLinkController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('magic-link.verify');

});

// Shopify session auth (GET — Shopify app redirects back with ?shop= param)
// Outside guest/auth middleware so it works for both logged-in and new users
Route::get('auth/shopify', [ShopifyAuthController::class, 'connect'])
    ->middleware('throttle:5,1')
    ->name('auth.shopify');

Route::middleware('auth')->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // Change password from profile settings (UpdatePasswordForm.vue posts here).
    Route::put('password', [PasswordController::class, 'update'])
        ->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    Route::get('logout', [AuthenticatedSessionController::class, 'destroy']);
});
