<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AdminAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureIsAdmin
{
    /**
     * Handle an incoming request.
     *
     * Resolves through impersonation: an admin who is impersonating a regular
     * user keeps admin-panel access (the impersonated user's is_admin is false,
     * so a bare $request->user() check would 403 the whole admin group).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! AdminAccess::isAdmin($request->user())) {
            abort(403, 'Admin access required.');
        }

        return $next($request);
    }
}
