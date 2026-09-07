<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * BR-010 — Owner provisioning. In Phase 1, /register exists in the
 * codebase but must be feature-flagged OFF (INVITE_CODE_REQUIRED=true).
 * Any hit to a registration route returns 404 — self-service does not
 * exist. The sole owner account is created by artisan command.
 */
class EnsureRegistrationIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('scoutedge.invite_required')) {
            abort(404);
        }

        return $next($request);
    }
}
