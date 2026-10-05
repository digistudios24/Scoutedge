<?php

namespace App\Http\Controllers;

use Laravel\Cashier\Http\Controllers\WebhookController as CashierWebhookController;

/**
 * Stripe webhook ingress.
 *
 * Thin subclass of Cashier's own WebhookController — the base class
 * already handles the five events we care about (subscription
 * created/updated/deleted + invoice succeeded/failed) and keeps our
 * subscriptions / subscription_items tables in sync.
 *
 * This subclass exists so a future hook (e.g. flipping users.role
 * from 'subscriber' → the paid state, firing a welcome email, writing
 * an audit row) can be added by overriding one of the handleX methods
 * WITHOUT touching the vendor controller.
 *
 * Route: POST /stripe/webhook (see routes/billing.php). CSRF is
 * disabled on that route because Stripe signs the request with its
 * own HMAC — see Cashier's VerifyWebhookSignature middleware.
 */
class StripeWebhookController extends CashierWebhookController
{
    //
}
