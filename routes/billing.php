<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\StripeWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Billing routes
|--------------------------------------------------------------------------
|
| Stripe-side surface area:
|   • /billing/checkout/{plan} — session + redirect to Stripe Checkout
|   • /billing/portal          — Stripe-hosted customer portal
|   • /billing/success         — post-checkout "welcome aboard" page
|   • /billing/cancel          — bail-out landing
|   • /stripe/webhook          — Stripe → us; CSRF-exempt, HMAC-verified
|
| Required by bootstrap/app.php's withRouting(then: ...) closure.
*/

// IMPORTANT: billing routes need the `web` middleware group explicitly.
// They're registered via bootstrap/app.php's withRouting(then: ...) closure
// which runs OUTSIDE the main web/api group assignment, so without 'web'
// here the session middleware never fires — Auth::user() returns null,
// `auth` middleware thinks the user is a guest and 302s to /login, which
// then resolves the session (because /login IS in the web group), logs
// the user in, and bounces them to /dashboard. The user never actually
// reaches the billing controller.
Route::middleware(['web', 'auth', 'verified'])->prefix('billing')->name('billing.')->group(function () {
    Route::get('/checkout/{plan}', [BillingController::class, 'checkout'])->name('checkout');
    Route::get('/portal', [BillingController::class, 'portal'])->name('portal');
    Route::get('/success', [BillingController::class, 'success'])->name('success');
    Route::get('/cancel', [BillingController::class, 'cancel'])->name('cancel');
});

// Stripe → us. CSRF-exempt because Stripe signs the request with its own
// HMAC (Cashier's VerifyWebhookSignature middleware checks STRIPE_WEBHOOK_SECRET).
// Only `web` here (no CSRF enforcement inside Stripe's HMAC path).
Route::middleware('web')->group(function () {
    Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
        ->name('cashier.webhook');
});
