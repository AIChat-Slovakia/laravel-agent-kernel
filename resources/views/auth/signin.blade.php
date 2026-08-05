<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in to Selzee | Your AI Content Team</title>
    <meta name="description" content="Sign in to Selzee, your AI content team that plans, produces, and ships content for scaling DTC brands. New here? Create an account.">
    <meta name="robots" content="noindex,nofollow">
    @include('partials.favicon')
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, sans-serif; background: #fafafa; color: #111; }
        .wrap { min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 24px; }
        .card { width: 100%; max-width: 400px; background: #fff; border: 1px solid #e7e7e2; border-radius: 12px; padding: 32px; }
        h1 { margin: 0 0 8px; font-size: 20px; font-weight: 600; }
        p.sub { margin: 0 0 24px; font-size: 13px; color: #666; }
        label { display: block; font-size: 13px; font-weight: 500; margin-bottom: 6px; color: #333; }
        input[type=email], input[type=password] { width: 100%; padding: 10px 12px; font-size: 14px; border: 1px solid #d4d4d0; border-radius: 8px; background: #fff; }
        input:focus { outline: 2px solid #111; outline-offset: 1px; border-color: #111; }
        .field + .field { margin-top: 16px; }
        .remember { margin-top: 16px; display: flex; align-items: center; gap: 8px; font-size: 13px; color: #444; }
        button.primary { width: 100%; margin-top: 24px; padding: 11px 16px; font-size: 14px; font-weight: 600; color: #fff; background: #111; border: 0; border-radius: 8px; cursor: pointer; }
        button.primary:hover { background: #000; }
        .divider { display: flex; align-items: center; gap: 12px; margin: 20px 0; color: #999; font-size: 12px; }
        .divider::before, .divider::after { content: ""; flex: 1; height: 1px; background: #e7e7e2; }
        a.slack { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; padding: 11px 16px; font-size: 14px; font-weight: 600; color: #111; background: #fff; border: 1px solid #d4d4d0; border-radius: 8px; text-decoration: none; }
        a.slack:hover { background: #f7f7f5; }
        .error { margin: 0 0 16px; padding: 10px 12px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; font-size: 13px; color: #991b1b; }
        .footer { margin-top: 20px; text-align: center; font-size: 13px; color: #666; }
        .footer a { color: #111; text-decoration: underline; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <h1>Sign in</h1>
            <p class="sub">Use your email and password, or sign in with Slack.</p>

            @if ($errors->any())
                <div class="error">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('signin') }}">
                @csrf

                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" autocomplete="username" required value="{{ old('email') }}">
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>

                <label class="remember">
                    <input type="checkbox" name="remember" value="1">
                    Remember me
                </label>

                <button type="submit" class="primary">Sign in</button>
            </form>

            <div class="divider">or</div>

            <a class="slack" href="{{ route('auth.slack') }}">Sign in with Slack</a>

            <p class="footer">Need an account? <a href="{{ route('signup') }}">Sign up</a></p>
        </div>
    </div>
</body>
</html>
