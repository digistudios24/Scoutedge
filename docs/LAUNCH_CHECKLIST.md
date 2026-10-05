# ScoutEdge — Launch Readiness Checklist

Authoritative checklist for taking ScoutEdge from owner-only to public. Items are grouped by "I/we can do this in code" vs "requires an account / API key / Hostinger panel click." Finish all 14 → safe to accept payments from strangers.

Last updated: 2026-10-04

---

## Code work (handled by the team of agents + inline fixes, 2026-10-04)

| # | Item | Status | File / Reference |
|---|---|---|---|
| 1 | Flip `invite_required` → false at launch | ⏳ Daniel | **Remove** `INVITE_CODE_REQUIRED=true` from prod `.env` (default is already false in `config/scoutedge.php`). Run `php artisan config:clear` after. |
| 2 | Stripe billing scaffold (Cashier) | ⏳ Agent 4 | New: `routes/billing.php`, `app/Http/Controllers/BillingController.php`, migrations, Pricing CTA wiring. See [STRIPE_SETUP.md](./STRIPE_SETUP.md). |
| 3 | Legal pages (ToS + Privacy + Responsible Gambling + Contact) | ⏳ Agent 1 | New: `resources/views/legal/*.blade.php` + `routes/legal.php` + footer links. **Must be reviewed by legal counsel before launch** — the agent's output is a template. |
| 5 | Email verification + password reset QA | ⏳ Agent 2 | Rate limiting on `/login`, `/register`, `/forgot-password`, `/reset-password`. See [AUTH_HARDENING.md](./AUTH_HARDENING.md). |
| 7 | Sentry error monitoring | ⏳ Agent 3 | SDK install + `config/sentry.php` + exception handler wiring. See [SENTRY_SETUP.md](./SENTRY_SETUP.md). |
| 8 | Last-updated indicator on `/today` | ⏳ Deferred | Small addition — if useful, add after the ops work lands. |
| 9 | Mobile polish pass | ⏳ Agent 5 | See [MOBILE_PASS.md](./MOBILE_PASS.md) when the agent finishes. |
| 10 | Clickable gambling helpline + Responsible Gambling page | ⏳ Agent 1 | Covered inside the Legal / Content agent brief. |
| 12 | Rate limiting on auth endpoints | ⏳ Agent 2 | Covered inside the auth hardening brief. |
| 13 | Age-verification checkbox at signup | ⏳ Agent 2 (part of auth brief) | Covered inside the auth hardening brief. |
| 14 | Support channel + Contact page | ⏳ Agent 1 | Covered inside the Legal / Content agent brief. |

## Requires Daniel's action (account + env vars)

### #4 — Nightly cron on Hostinger

**Why:** Without this, the snapshot pipeline never runs. `/yesterday` and `/stats` stay empty forever.

```bash
# 1. SSH into Hostinger OR open hPanel → Advanced → Cron Jobs
# 2. Add this entry — runs every minute:
* * * * * cd ~/domains/scoutedge.site/public_html && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

**Verify:** `php artisan schedule:list` should show rows for `slate:snapshot` and `slate:grade` across the four sports.

**Backfill history:** Once cron is live, run once to populate the past 7 days:

```bash
cd ~/domains/scoutedge.site/public_html
php artisan slate:backfill --sport=mlb --days=7
php artisan slate:backfill --sport=nfl --days=7
php artisan slate:backfill --sport=nhl --days=7
php artisan slate:backfill --sport=nba --days=7
```

Each call takes 1–2 minutes.

Full details in [CRON_SETUP.md](./CRON_SETUP.md) (written by Agent 1).

### #6 — Real book odds (deferred per `feedback_no_paid_apis` memory)

Previous Odds API free tier burned 500 credits in one `odds:warm` run because player-prop markets cost 10 credits each. **Not reviving unless Daniel explicitly approves a paid tier.** Edge Board currently shows model probability only ("Beat this at your book") — scope this down to "model edge over historical hit rate" if the ambiguity is a problem.

### #11 — Automated nightly DB backup

Enable in hPanel → Databases → Backups → "Automatic Backups" (daily, 30-day retention on free tier). Then verify restore works by downloading one backup and importing to a staging DB.

Full details in [DB_BACKUP.md](./DB_BACKUP.md) (written by Agent 1).

---

## After the agents land

1. I merge each agent's worktree back to `main` sequentially.
2. Daniel runs on Hostinger:
   ```bash
   cd ~/domains/scoutedge.site/public_html
   git pull
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan config:clear
   php artisan view:clear
   ```
3. Daniel adds env vars one at a time as each service is set up:
   - `SENTRY_LARAVEL_DSN` (after creating Sentry project)
   - `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_PICKS_PRICE_ID` (after creating Stripe product + webhook)
4. Add Hostinger cron entry + enable DB backups.
5. Run the four `slate:backfill` commands.
6. Flip `INVITE_CODE_REQUIRED` out of `.env`.
7. Smoke-test registration + checkout with a Stripe test card.
8. **Launch to 20 beta users.**

---

## Not blockers but worth doing after launch

- Replace the manual landing-page "receipts" quotes with real user quotes after you have some
- CDN for the four `public/images/landing/*.png` photos (currently served from Hostinger)
- Queue worker for the daily digest emails (currently sync — fine at low volume)
- Playwright or Dusk e2e tests covering: register → verify → subscribe → first flag → verdict → stats
