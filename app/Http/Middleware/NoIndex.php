<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a response as noindex via the X-Robots-Tag header.
 *
 * Used for client-rendered funnel pages (e.g. /onboarding) that ship an
 * empty HTML shell and have no business in search results. The header is
 * honoured by crawlers without executing JS, unlike a client-injected
 * <meta name="robots"> tag.
 */
final class NoIndex
{
    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
