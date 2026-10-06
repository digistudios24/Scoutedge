<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

/**
 * Stripe-side billing surface.
 *
 * Thin wrapper over Cashier's Billable trait on the User model:
 *   • checkout({plan})  — Stripe Checkout session for a mapped price_id
 *   • portal()          — Stripe-hosted customer portal
 *   • success()         — post-checkout landing (3s auto-advance to /pick)
 *   • cancel()          — bail-out landing
 *
 * Plan → Stripe price_id resolution happens through config('cashier.plans')
 * so the controller stays agnostic of specific SKUs; adding a plan is a
 * config + env edit, not a code change.
 */
class BillingController extends Controller
{
    /**
     * Build a Stripe Checkout session for the given plan and 303 to it.
     *
     * 404 if the plan slug is not registered in config('cashier.plans'),
     * or if its price_id env var is unset — a misconfigured prod should
     * fail loudly at the checkout boundary, not silently invoice $0.
     */
    public function checkout(Request $request, string $plan): SymfonyRedirect
    {
        \Log::info('[billing-debug] checkout entered plan='.$plan.' user='.($request->user()?->id ?? 'null').' email='.($request->user()?->email ?? 'null'));

        $priceId = config("cashier.plans.{$plan}");

        \Log::info('[billing-debug] priceId='.($priceId ?: 'EMPTY'));

        abort_if(empty($priceId), 404);

        try {
            $redirect = $request->user()
                ->newSubscription('default', $priceId)
                ->checkout([
                    'success_url' => route('billing.success').'?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url'  => route('billing.cancel'),
                ]);
            \Log::info('[billing-debug] checkout session created class='.get_class($redirect));
            return $redirect;
        } catch (\Throwable $e) {
            \Log::error('[billing-debug] checkout threw '.$e::class.': '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Hand the user off to Stripe's customer portal (payment method
     * updates, invoice history, cancellation). Returns them to /pick
     * when they close the portal.
     */
    public function portal(Request $request): SymfonyRedirect
    {
        return $request->user()->redirectToBillingPortal(route('pick.today'));
    }

    /**
     * Post-checkout success landing. The webhook (handled by
     * StripeWebhookController) is what actually flips the subscription
     * row + role; this view is only the UX bridge while that lands.
     */
    public function success(): View
    {
        return view('billing.success');
    }

    /**
     * Checkout was cancelled before payment. No charges, no state change.
     */
    public function cancel(): View
    {
        return view('billing.cancel');
    }
}
