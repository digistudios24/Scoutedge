# Stripe setup — ScoutEdge Picks ($29/mo)

One-time dashboard setup for Laravel Cashier 15.x. Everything else is already wired
(controllers, routes, migration, Pricing CTA, subscriber gate). Finish these steps,
drop the four values into `.env`, run the migration, and the "Start subscription"
button starts billing people.

## 1. Create the Stripe account

- Sign up at https://dashboard.stripe.com — one account for ScoutEdge.
- Verify the business entity so you can leave test mode. All work below can start
  in **test mode** (toggle top-right of the dashboard); flip to **live** once the
  test cards (step 5) pass end to end.
- Grab the API keys from Developers → API keys:
  - **Publishable key** → `STRIPE_KEY`
  - **Secret key** → `STRIPE_SECRET`

## 2. Create the $29/mo product

- Catalog → Add product
  - Name: `ScoutEdge Picks`
  - Pricing model: **Standard pricing**, **Recurring**, **$29.00 USD / month**
- After saving, open the price row and copy the price id (`price_...`) into
  `STRIPE_PICKS_PRICE_ID`. The plan slug `picks` in `config/cashier.php` resolves
  to this env var; no code change needed when the price id rotates.

## 3. Create the webhook endpoint

- Developers → Webhooks → Add endpoint
  - Endpoint URL: `https://scoutedge.site/stripe/webhook`
  - Events to send:
    - `customer.subscription.created`
    - `customer.subscription.updated`
    - `customer.subscription.deleted`
    - `invoice.payment_succeeded`
    - `invoice.payment_failed`
- After the endpoint is saved, reveal and copy its **signing secret** (`whsec_...`)
  into `STRIPE_WEBHOOK_SECRET`. Cashier's `VerifyWebhookSignature` middleware uses
  this to reject anything that isn't actually from Stripe.

## 4. Enable the customer portal

- Settings → Billing → Customer portal → Activate.
  - Allow customers to cancel subscriptions, update payment methods, view invoice
    history. Branding / return URL can stay default — our `BillingController::portal`
    sends them back to `/pick` on close.

## 5. Deploy to prod

```bash
# From ~/domains/scoutedge.site/public_html on Hostinger (NOT scouting-log/).
composer install --no-dev --optimize-autoloader
php artisan migrate --force       # applies 2026_10_04_000001_create_cashier_tables
php artisan config:clear
```

## 6. Smoke test with Stripe test cards

Keep `.env` on **test** keys for this pass.

- Load `/#pricing` while logged in → click "Start subscription" → should 303 to
  Stripe Checkout for a $29/mo subscription.
- Pay with `4242 4242 4242 4242`, any future expiry, any CVC, any ZIP. Success
  bounces to `/billing/success` and auto-advances to `/pick` after 3s.
- Verify the webhook: dashboard webhook row should show 2xx deliveries for
  `customer.subscription.created` + `invoice.payment_succeeded`. In the DB, the
  user should now have a row in `subscriptions` with `stripe_status=active`.
- Cancel from Stripe portal (`/billing/portal`) → webhook fires
  `customer.subscription.updated` with `cancel_at_period_end=true`; `/pick`
  keeps working until period end, then the 402 paywall takes over.
- Failed-payment path: card `4000 0000 0000 0341`.

Only after all four events deliver cleanly in test, swap `.env` to the live keys +
live `STRIPE_PICKS_PRICE_ID` + live webhook secret, and repeat the "Start
subscription" click once with a real card.
