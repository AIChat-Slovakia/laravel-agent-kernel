<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;
use RuntimeException;

/**
 * Drop-in replacement for Laravel's bare `throttle:N,1` middleware that scopes
 * the rate-limit counter per route instead of sharing one bucket across the
 * whole app.
 *
 * Why this exists: Laravel's stock resolveRequestSignature() keys the counter
 * by sha1($user->id) for an authenticated request — with NO route component and
 * an empty prefix. That means every `throttle:N,1` route in the app increments
 * a SINGLE shared counter per user. A user walking through onboarding (page
 * loads + status polling + install redirects, all bare-throttled) blows through
 * the smallest declared cap (10/min) on background traffic, so the very first
 * click on, say, install-clickup 429s. (For guests the stock signature is
 * domain|ip — also route-blind, so the same collapse happens per IP.)
 *
 * We keep the ergonomic `throttle:N,1` declarations and just fold the route
 * name into the signature so each route gets its own bucket. Named limiters
 * route through handleRequestUsingNamedLimiter() and never call this method, so
 * they are unaffected.
 */
final class ThrottleRequests extends BaseThrottleRequests
{
    /**
     * Resolve the request signature, scoped per route so bare-throttle counters
     * don't collide across routes for the same user/IP.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    protected function resolveRequestSignature($request): string
    {
        $route = $request->route();
        $routeKey = $route?->getName() ?? $route?->uri() ?? 'unknown';

        if ($user = $request->user()) {
            return $this->hashIdentifier($routeKey.'|'.$user->getAuthIdentifier());
        }

        if ($route) {
            return $this->hashIdentifier($routeKey.'|'.$route->getDomain().'|'.$request->ip());
        }

        throw new RuntimeException('Unable to generate the request signature. Route unavailable.');
    }

    /**
     * Mirror of the base class's private formatIdentifier(): hash unless the app
     * has opted out via ThrottleRequests::shouldHashKeys(false).
     */
    private function hashIdentifier(string $value): string
    {
        return self::$shouldHashKeys ? sha1($value) : $value;
    }
}
