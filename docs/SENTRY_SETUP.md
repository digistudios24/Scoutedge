# Sentry setup — ScoutEdge

Production error monitoring. Before this was wired, prod exceptions lived only
in `storage/logs/laravel.log` on Hostinger and nobody noticed them until a user
complained. Sentry fixes that.

## One-time account + project setup

1. **Create a Sentry account** at <https://sentry.io/signup/>. The free
   Developer tier covers 5,000 errors/month and 10k performance units — plenty
   for ScoutEdge at current traffic.
2. **Create a new project** in Sentry:
   - Platform: **Laravel**
   - Alert frequency: default (alert me on every new issue) is fine
   - Team: default
3. On the project's **Client Keys (DSN)** page, copy the DSN. It looks like
   `https://abcdef1234567890@o123456.ingest.sentry.io/7891011`.

## Wire it to production (Hostinger)

ScoutEdge Laravel lives at `~/domains/scoutedge.site/public_html/` on Hostinger
(not the `scouting-log/` subfolder the older docs describe).

1. SSH into Hostinger and edit `.env`:
   ```
   SENTRY_LARAVEL_DSN=https://abcdef...@o123456.ingest.sentry.io/7891011
   SENTRY_TRACES_SAMPLE_RATE=0.1
   ```
   Leave `SENTRY_LARAVEL_DSN` blank on local/dev — the service provider skips
   binding when the DSN is empty, so nothing ships from your laptop.
2. Clear the cached config so the new env vars take effect:
   ```
   php artisan config:clear
   ```
   (If prod uses `php artisan config:cache`, re-cache afterwards:
   `php artisan config:cache`.)
3. Composer install the new dependency on prod (Daniel runs this manually —
   the agents don't touch composer on the server):
   ```
   composer install --no-dev --optimize-autoloader
   ```

## Verify it works

1. On the Hostinger box, open tinker and throw a test exception:
   ```
   php artisan tinker
   >>> throw new Exception('sentry test from scoutedge prod');
   ```
2. In Sentry, go to **Issues** for the ScoutEdge project. The exception should
   show up within ~30 seconds, tagged with `environment: production`.
3. Resolve the test issue in the Sentry UI so it doesn't clutter the dashboard.

If nothing arrives:
- Double-check the DSN in `.env` matches the Client Keys page exactly.
- Confirm `php artisan config:clear` ran (cached config will keep the old
  blank DSN).
- Check `storage/logs/laravel.log` for `Sentry` lines — the SDK logs its own
  transport errors there.

## What is NOT sent

The reporter in `bootstrap/app.php` deliberately filters:

- `Symfony\Component\HttpKernel\Exception\NotFoundHttpException` — every bot
  scraping `/wp-admin.php` and friends. Pure noise.
- `Illuminate\Auth\AuthenticationException` — unauthed users bouncing off
  owner-only routes. Expected behavior, not an error.
- `Illuminate\Validation\ValidationException` — normal form validation.

Everything else — DB errors, Livewire 500s, bind failures, our own thrown
exceptions — ships to Sentry.

## Tuning

- **Too noisy?** Lower `SENTRY_TRACES_SAMPLE_RATE` toward `0.01` or add more
  exception classes to the skip list in `bootstrap/app.php`.
- **Burning quota?** The free tier caps at 5k/month. If we routinely exceed,
  either upgrade the plan or widen the filter list.
- **Want profiling?** Set `SENTRY_PROFILES_SAMPLE_RATE=0.1` in `.env`.
  Default is `0.0` — not needed yet.
