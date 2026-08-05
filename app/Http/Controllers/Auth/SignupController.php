<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserSignupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class SignupController extends Controller
{
    public function register(Request $request, UserSignupService $signupService): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        $user = $signupService->register(
            email: $data['email'],
            password: $data['password'],
            authProvider: 'password',
            analyticsMethod: 'password_signup',
        );

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/employees');
    }
}
