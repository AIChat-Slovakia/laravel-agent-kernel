<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Frontend assets unavailable</title>
    <style>
        body {
            margin: 0;
            font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            background: #0b1220;
            color: #dbe4ff;
        }
        .container {
            max-width: 900px;
            margin: 4rem auto;
            background: #111a2c;
            border: 1px solid #2a395a;
            border-radius: 14px;
            padding: 2rem;
            line-height: 1.5;
        }
        h1 {
            margin: 0 0 0.75rem;
            font-size: 1.5rem;
            color: #ffffff;
        }
        .muted {
            color: #9db0d8;
            margin-bottom: 1rem;
        }
        .card {
            background: #0f172a;
            border: 1px solid #253553;
            border-radius: 10px;
            padding: 1rem;
            margin-top: 1rem;
        }
        code {
            color: #9ce1ff;
            background: #0b1324;
            padding: 0.1rem 0.3rem;
            border-radius: 4px;
        }
        ul {
            margin: 0.5rem 0 0 1.2rem;
        }
    </style>
</head>
<body>
<main class="container">
    <h1>Service temporarily unavailable</h1>
    <p class="muted">
        Frontend assets are missing or stale, so this page cannot be rendered right now.
        This is an operator/deployment issue, not a user input issue.
    </p>

    <div class="card">
        <strong>Request:</strong> <code>{{ $requestPath }}</code><br>
        <strong>Hot file:</strong> <code>{{ $hotPath }}</code> ({{ $hotExists ? 'present' : 'missing' }})<br>
        <strong>Manifest:</strong> <code>{{ $manifestPath }}</code> ({{ $manifestExists ? 'present' : 'missing' }})
    </div>

    <div class="card">
        <strong>Recovery checklist</strong>
        <ul>
            <li>Run <code>npm ci && npm run build</code> during deployment.</li>
            <li>Ensure <code>public/build/manifest.json</code> and <code>public/build/assets/*</code> are deployed with the release.</li>
            <li>Ensure <code>public/hot</code> is not present in non-dev/prod runtimes.</li>
            <li>Reload PHP workers after deploy so fresh config/view cache is used.</li>
        </ul>
    </div>
</main>
</body>
</html>
