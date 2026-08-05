<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\ViteException;
use Illuminate\Foundation\ViteManifestNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\AttachLogContext::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\AttachLogContext::class,
        ]);

        $middleware->alias([
            'has-api-key' => \App\Http\Middleware\EnsureHasApiKey::class,
            'admin' => \App\Http\Middleware\EnsureIsAdmin::class,
            // Per-route throttle keys. Stock `throttle:N,1` shares ONE counter
            // per user across every bare-throttle route, so background traffic
            // 429s unrelated clicks (e.g. the first onboarding install). Our
            // subclass folds the route name into the signature; named limiters
            // bypass this and are unaffected.
            'throttle' => \App\Http\Middleware\ThrottleRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * There is deliberately no `report` callback here: uncaught exceptions go to
         * Laravel's default logging (LOG_STACK) and nowhere else.
         *
         * ⚠️ If you add one to route exceptions somewhere — an error tracker, an
         * alert channel — return VOID, never `false`. Returning `false` stops
         * Laravel's default logging, so a bug in your reporter would take the log
         * line with it and leave you with no forensic trail at all.
         *
         * Worth knowing why this warning is here: upstream, this block carried a
         * `render` callback and no `report` callback for a long time. It read like
         * exception handling, reviewers treated it as wired, and uncaught exceptions
         * reached no alerting path whatsoever for months. A seam that looks
         * connected and never executes is the failure mode to watch for in this
         * codebase — not just here.
         */
        $exceptions->render(function (\Throwable $e, Request $request) {
            // Force JSON on api/* when the client didn't send
            // Accept: application/json. Agent tool calls and other
            // server-to-server clients often omit it — without this
            // short-circuit they'd fall through to Laravel's default which
            // renders the giant Ignition HTML page in app.debug=true,
            // blowing up the caller. When the client *does* expect JSON,
            // Laravel's default handler already renders proper JSON
            // (including 422 for ValidationException), so we leave it alone.
            if ($request->is('api/*') && ! $request->expectsJson()) {
                $status = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    ? $e->getStatusCode()
                    : 500;
                $payload = ['message' => $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    ? $e->getMessage()
                    : 'Server Error'];
                if (config('app.debug', false) && ! ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)) {
                    $payload['exception'] = $e::class;
                    $payload['file'] = $e->getFile();
                    $payload['line'] = $e->getLine();
                }

                return response()->json($payload, $status);
            }

            if ($request->expectsJson() || config('app.debug', false)) {
                return null;
            }

            $assetException = null;
            $current = $e;
            while ($current !== null) {
                if (
                    $current instanceof ViteManifestNotFoundException
                    || $current instanceof ViteException
                    || (
                        $current instanceof \ErrorException
                        && str_contains((string) $current->getFile(), 'Illuminate/Foundation/Vite.php')
                    )
                ) {
                    $assetException = $current;
                    break;
                }

                $current = $current->getPrevious();
            }

            if ($assetException === null) {
                return null;
            }

            $manifestPath = public_path('build/manifest.json');
            $hotPath = public_path('hot');

            Log::error('Frontend assets unavailable while rendering page.', [
                'path' => $request->path(),
                'exception_class' => $assetException::class,
                'exception_message' => Str::limit($assetException->getMessage(), 300),
                'vite_hot_exists' => file_exists($hotPath),
                'vite_manifest_exists' => file_exists($manifestPath),
            ]);

            return response()->view('errors.frontend-assets-unavailable', [
                'requestPath' => '/'.$request->path(),
                'hotPath' => $hotPath,
                'manifestPath' => $manifestPath,
                'hotExists' => file_exists($hotPath),
                'manifestExists' => file_exists($manifestPath),
            ], 503);
        });
    })->create();
