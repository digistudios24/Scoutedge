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

Route::middleware('auth')->prefix('billing')->name('billing.')->group(function () {
    Route::get('/checkout/{plan}', [BillingController::class, 'checkout'])->name('checkout');
    Route::get('/portal', [BillingController::class, 'portal'])->name('portal');
    Route::get('/success', [BillingController::class, 'success'])->name('success');
    Route::get('/cancel', [BillingController::class, 'cancel'])->name('cancel');
});

// Stripe → us. CSRF-exempt because Stripe signs the request with its own
// HMAC (Cashier's VerifyWebhookSignature middleware checks STRIPE_WEBHOOK_SECRET).
Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->name('cashier.webhook');
