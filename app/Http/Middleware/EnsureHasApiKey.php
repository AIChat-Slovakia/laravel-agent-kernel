<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureHasApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        // LiteLLM proxy is configured → every customer gets a per-agent
        // virtual key minted at provision time, so no user-supplied key is
        // ever needed. Skip the onboarding gate.
        if (config('services.litellm.master_key')) {
            return $next($request);
        }

        // Otherwise, require user to have their own API key
        if ($request->user() && ! $request->user()->hasValidApiKey()) {
            return redirect()->route('onboarding');
        }

        return $next($request);
    }
}
