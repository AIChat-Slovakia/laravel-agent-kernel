<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Logging\LogContext;
use App\Models\AiEmployee;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Pushes request-scoped labels into LogContext so every log emitted during
 * the request carries them: source=platform, request_id, flow (from route name),
 * user_id (after auth runs), employee_id (when route binds {employee}).
 *
 * Register globally in bootstrap/app.php for both web + api groups, AFTER
 * authentication middleware so Auth::id() is populated.
 */
final class AttachLogContext
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $labels = [
            'request_id' => (string) Str::uuid(),
            'flow' => $this->resolveFlow($request),
            'user_id' => Auth::id(),
            'employee_id' => $this->resolveEmployeeId($request),
        ];

        LogContext::push($labels);

        /** @var SymfonyResponse $response */
        $response = $next($request);

        $response->headers->set('X-Request-Id', $labels['request_id']);

        return $response;
    }

    public function terminate(Request $request, SymfonyResponse $response): void
    {
        unset($request, $response);
        LogContext::reset();
    }

    private function resolveFlow(Request $request): ?string
    {
        unset($request);
        $name = Route::currentRouteName();
        if (! is_string($name) || $name === '') {
            return null;
        }

        /** @var array<string, string> $map */
        $map = (array) config('observability.flow_map', []);
        $best = null;
        $bestLength = -1;
        foreach ($map as $prefix => $flow) {
            if (str_starts_with($name, $prefix) && strlen($prefix) > $bestLength) {
                $best = $flow;
                $bestLength = strlen($prefix);
            }
        }

        return $best;
    }

    private function resolveEmployeeId(Request $request): ?string
    {
        $employee = $request->route('employee');
        if ($employee instanceof AiEmployee) {
            return $employee->id;
        }
        if (is_string($employee) && $employee !== '') {
            return $employee;
        }

        return null;
    }
}
