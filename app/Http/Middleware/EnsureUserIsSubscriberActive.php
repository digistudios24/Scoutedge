<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * BR-011 — subscriber route guard.
 *
 * Two failure modes, handled distinctly:
 *   1. Authenticated subscriber whose subscription_status is NOT
 *      active/trialing → render the friendly `errors.subscription-inactive`
 *      view with HTTP 402 (Payment Required). This is a paywall state, not
 *      a permission failure — a raw 403 misdescribes it.
 *   2. Authenticated user of any other role reaching a subscriber route →
 *      abort 403. The paywall message would mislead them into thinking a
 *      payment fixes it; it doesn't.
 *
 * Unauthenticated requests never reach this middleware — the `auth`
 * middleware in the route group short-circuits first and redirects to
 * login, which is the correct UX.
 *
 * NOTE: 'trialing' is included pre-emptively; the migration-000002 enum
 * does not yet accept it. Adding the value will Just Work here.
 */
class EnsureUserIsSubscriberActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Defense-in-depth. `auth` middleware handles null-user, but if the
        // ordering ever regresses we don't want a NullPointer masquerading
        // as a paywall.
        abort_unless($user, 403);

        if ($user->role !== 'subscriber') {
            abort(403);
        }

        // Two independent signals that this user has paid access:
        //   (a) Cashier — a 'default' subscription that is active or on
        //       trial. This is the authoritative post-Stripe truth and
        //       is maintained by the StripeWebhookController.
        //   (b) Legacy manual flag — `subscription_status` in the users
        //       enum, set out-of-band by the owner CLI commands before
        //       Stripe was wired up. Kept as a fallback so the manual
        //       Phase 2 cohort (and any dev-env seeded subscriber) keeps
        //       working during the Stripe cutover.
        $hasCashier = method_exists($user, 'subscribed') && $user->subscribed('default');
        $hasLegacy  = in_array($user->subscription_status, ['active', 'trialing'], true);

        if (! $hasCashier && ! $hasLegacy) {
            return response()
                ->view('errors.subscription-inactive', [], 402);
        }

        return $next($request);
    }
}
