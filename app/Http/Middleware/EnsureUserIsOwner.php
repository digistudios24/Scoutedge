<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PERMISSION-MATRIX / BR-011 — owner-only route guard.
 * `role='owner'` in schema ⟺ `is_owner=1` in Aisha's docs (FOUNDER-DECISIONS-LOG #C2).
 */
class EnsureUserIsOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->role === 'owner', 403);

        return $next($request);
    }
}
