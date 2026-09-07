# ScoutEdge — Hardening Checklist (Phase 0 / Phase 1)

**Owner:** security-lead (Aisha)
**Applies to:** Laravel 12 + Livewire 3 + MySQL on Hostinger shared hosting.
**Ownership legend:** BL = backend-lead · DO = devops-lead · FE = frontend-lead · TA = test-automation · SL = security-lead.
**Definition of done:** all boxes ticked before Gate 14 (security sign-off) at release.

---

## A. CSRF

- ☐ Every non-GET form (Blade + Livewire) protected by CSRF. Livewire wire round-trips are CSRF-protected by default — **verify with a feature test** that a POST to a Livewire component's endpoint without a valid `X-CSRF-TOKEN` returns 419. (BL + TA)
- ☐ `VerifyCsrfToken::$except` is empty except for `/webhooks/whop` (which uses HMAC instead). (BL)
- ☐ SameSite cookie mode `lax` (see section D) provides defence-in-depth against CSRF from third-party origins. (DO)

## B. Rate limiting

- ☐ `RouteServiceProvider` defines named limiters. (BL)
- ☐ **Login:** `Limit::perMinute(5)->by($ip)` + `Limit::perMinutes(15, 5)->by($request->input('email').'|'.$ip)`. Both must trigger before password check. (BL)
- ☐ **Register:** `Limit::perMinute(3)->by($ip)`. (BL)
- ☐ **Password reset request:** `Limit::perMinute(3)->by($ip . '|' . $request->input('email'))`. (BL)
- ☐ **Flag submission (owner):** `Limit::perMinute(30)->by($user->id)` — protects against a compromised owner session being used to flood. (BL)
- ☐ **Verdict submission (owner):** `Limit::perMinute(60)->by($user->id)`. (BL)
- ☐ **Webhook receiver (Phase 4):** `Limit::perMinute(120)->by($ip)`; distinct from provider retry logic. (BL)
- ☐ 429 response returns generic body; no `Retry-After` on auth endpoints. (BL)
- ☐ Feature tests assert 429 behaviour on login, register, flag POST. (TA)

## C. Password rules

- ☐ Min length **12 chars**. (BL)
- ☐ No forced complexity (per NIST 800-63B — length beats character-class rules). (BL)
- ☐ Bcrypt cost = 12 (Laravel default). (BL)
- ☐ Registration and password-change forms both apply the same rule. (BL)
- ☐ HIBP breach check deferred to **Phase 2** (see open question in threat model). Placeholder validator stub in `App\Rules\NotBreached` returning `pass` in Phase 1. (BL)
- ☐ Password confirmation required on password change and on delete-account. (BL)

## D. Session config (`config/session.php` + `.env`)

- ☐ `SESSION_DRIVER=database` (Hostinger constraint — no Redis). (BL + DO)
- ☐ `sessions` table created via `php artisan session:table` migration; `user_id` index present. (BL)
- ☐ `SESSION_LIFETIME=120` (minutes). (DO)
- ☐ `SESSION_EXPIRE_ON_CLOSE=false`. (DO)
- ☐ `SESSION_ENCRYPT=true`. (DO)
- ☐ `SESSION_SECURE_COOKIE=true` (HTTPS-only). (DO)
- ☐ `SESSION_HTTP_ONLY=true`. (DO)
- ☐ `SESSION_SAME_SITE=lax`. (DO)
- ☐ `SESSION_DOMAIN` matches production host exactly (no leading dot unless needed for subdomains). (DO)
- ☐ Session id regenerated on login — assert with test: capture cookie before login, post credentials, assert cookie changed. (TA)
- ☐ Session id regenerated on logout (`session()->invalidate()` + `regenerateToken()`). (BL)
- ☐ Daily `sessions:prune` scheduled task (or MySQL event) to purge expired rows. (BL)

## E. `.env` and secrets placement

- ☐ App deployed to `~/private_scoutedge/` on Hostinger; only `public/` symlinked to `~/public_html/`. (DO)
- ☐ `.env` lives in `~/private_scoutedge/.env` — **outside** webroot. (DO)
- ☐ Release runbook step: after every deploy, run `curl -sSI https://scoutedge.tld/.env` and assert a 404 or 403. (DO + SL)
- ☐ `.env` file mode `600` (or `640` with group `www-data` if PHP-FPM runs as separate user). (DO)
- ☐ `APP_KEY` generated per environment via `php artisan key:generate` — never committed. (DO)
- ☐ `.env.example` committed with placeholder values only. (BL)
- ☐ Whop / Stripe secrets stored in `.env` under distinct names (`WHOP_WEBHOOK_SECRET`, `STRIPE_WEBHOOK_SECRET`). Not referenced in code except via `config()` reads. (BL)
- ☐ No secret ever committed to git — `git-secrets` or `gitleaks` runs in CI pre-commit. (DO)

## F. Filesystem permissions on Hostinger

- ☐ App root (`~/private_scoutedge/`): `750`. (DO)
- ☐ `storage/`: `775`, recursive; owner `daniel`, group `www-data` (or Hostinger's equivalent PHP-FPM group). (DO)
- ☐ `bootstrap/cache/`: `775`, recursive. (DO)
- ☐ `.env`: `640` (or `600`). (DO)
- ☐ `storage/logs/*`: not readable by other users; verify `ls -la` after deploy. (DO)
- ☐ Public writable dirs: NONE. `public/` is symlinked, no user uploads in Phase 1. (DO)
- ☐ `.htaccess` in `storage/` and `bootstrap/` explicitly denies all (belt-and-braces even though outside webroot). (DO)

## G. Debug / dev tooling in production

- ☐ `APP_DEBUG=false` in production `.env`. (DO)
- ☐ `APP_ENV=production` in production `.env`. (DO)
- ☐ Guard in `App\Providers\AppServiceProvider::register()`:
  `if ($this->app->environment('production') && config('app.debug') === true) { throw new \RuntimeException('APP_DEBUG must be false in production'); }` — fails fast if the flag ever slips. (BL)
- ☐ `barryvdh/laravel-debugbar` in `require-dev` only; `composer install --no-dev --optimize-autoloader` on deploy. (DO)
- ☐ `laravel/telescope` not installed. If ever added, register only in local env. (BL)
- ☐ Ignition (Laravel's error page) disabled in prod via `IGNITION_ENABLED=false` (or verify `APP_DEBUG=false` suppresses it). (DO)

## H. Error pages / stack trace redaction

- ☐ Custom `resources/views/errors/500.blade.php` — generic message, no framework branding, no request id echoed unless we ship a support flow. (BL + FE)
- ☐ Custom `errors/403.blade.php` — subscriber-facing "This area is for the log owner only." No hint that a given `flag_id` exists. (BL + FE)
- ☐ Custom `errors/404.blade.php` — generic. (BL + FE)
- ☐ Custom `errors/419.blade.php` — "Your session expired, please log in again." (BL + FE)
- ☐ Custom `errors/429.blade.php` — generic, no `Retry-After` on auth. (BL + FE)
- ☐ `App\Exceptions\Handler::render()` returns the redacted 500 view in prod regardless of the debug flag (double guard). (BL)
- ☐ Exception context logger strips `password`, `password_confirmation`, `current_password`, cookie header, `Authorization` header before writing to `storage/logs`. (BL)

## I. HTTPS / transport

- ☐ Hostinger's free Let's Encrypt cert issued and auto-renewing on the production host. (DO)
- ☐ HTTP → HTTPS redirect at Hostinger level (hPanel toggle) AND in Laravel: `URL::forceScheme('https')` in `AppServiceProvider::boot()` for production. (BL + DO)
- ☐ `Strict-Transport-Security: max-age=31536000; includeSubDomains` header set (middleware). (BL)
- ☐ `X-Content-Type-Options: nosniff`. (BL)
- ☐ `X-Frame-Options: DENY` (or CSP `frame-ancestors 'none'`). (BL)
- ☐ `Referrer-Policy: same-origin`. (BL)
- ☐ Content-Security-Policy header set — restrictive default; allow-list for Livewire's inline requirements only. (FE + BL)
- ☐ `Permissions-Policy: interest-cohort=()` (or full opt-out list). (BL)

## J. Auth-specific hardening

- ☐ Register form defaults `is_owner=0`, `subscription_status='none'` — hard-coded in `RegisterController`, not derived from input. (BL)
- ☐ `User` model `$fillable` excludes `is_owner`, `subscription_status`, `whop_customer_id`, `email_verified_at`. (BL)
- ☐ Architectural test: static grep for `->is_owner = ` and `->subscription_status = ` — allowed only in `App\Console\Commands\Users\*` and in Whop webhook handler (Phase 4). Any other file = fail. (TA + SL)
- ☐ Feature test: subscriber POSTs `is_owner=1` to `/profile` update — asserts field unchanged. (TA)
- ☐ Feature test: guest POSTs to `/register` with `is_owner=1` — asserts user created with `is_owner=0`. (TA)
- ☐ Login errors use uniform text "These credentials do not match our records." (BL)
- ☐ Password reset uses uniform "If that email exists, a reset link has been sent." (BL)
- ☐ `auth_events` table populated on login success, login failure, logout, password change, role change (via artisan). (BL)

## K. Cross-tenant leakage guards (the #1 risk category)

- ☐ Every owner-only route registered under a `Route::middleware(['auth','owner'])->group(...)` — no owner-only route outside that group. (BL)
- ☐ `owner` middleware source-of-truth: `$request->user() && $request->user()->is_owner === true`. (BL)
- ☐ `subscriber.active` middleware source-of-truth: `$u && !$u->is_owner && in_array($u->subscription_status, ['active','trialing'], true)`. (BL)
- ☐ Every Livewire component under `App\Livewire\Owner\` calls `abort_unless(auth()->user()?->is_owner, 403)` in `mount()`. (FE)
- ☐ `FlagPolicy` methods `view/update/decide/delete` all check `$flag->user_id === $user->id`. (BL)
- ☐ `Flag` model has global scope `OwnerFlagsScope` — added in `Flag::booted()`. (BL)
- ☐ Livewire components that render Flag data declare `#[Locked]` on any `$flag`, `$flagId`, `$userId` property so subscribers cannot re-hydrate with a different id. (FE)
- ☐ Pick Card component never accepts a `Flag` model as input — only `PickCardDto`. Verified by type hint on the view's `@props`. (FE)
- ☐ Feature-test suite `tests/Feature/Security/SubscriberIsolationTest.php`:
  - subscriber GET `/flags` → 403
  - subscriber GET `/flags/active` → 403
  - subscriber GET `/stats` → 403
  - subscriber GET `/flags/{id-known-to-exist}` → 403 (not 404)
  - subscriber POST `/flags/{id}/verdict` → 403
  - subscriber GET `/pick` → 200 and response body contains ONLY `PickCardDto` public fields (assert absence of `observation`, `expires_at`, `confidence` raw value)
  - subscriber wire round-trip cannot mutate `$flag` or `$userId` on a locked Livewire prop (assert 403 or `PropertyNotFoundException`). (TA)
- ☐ Static grep at Gate 14: any occurrence of `Flag::` (double colon) in `app/` outside of the model definition, its migrations, and the `PickCardService` — flagged for review. (SL + appsec)
- ☐ Static grep at Gate 14: any `DB::table('flags')` occurrence — flagged for review. (SL + appsec)

## L. Dependency posture

- ☐ `composer.json` pins Laravel `^12.0`, PHP platform pin present. (BL)
- ☐ `composer audit` runs in CI on every PR and nightly; PR blocks on high/critical. (DO)
- ☐ `npm audit` runs in CI; PR blocks on high/critical (Livewire has minimal JS but Alpine + Vite are deps). (DO)
- ☐ `dependabot.yml` (or Hostinger-friendly equivalent) opens weekly PRs for security patches. (DO)
- ☐ No package installed from a git URL or unreleased branch in prod build. (BL)

## M. Logging & auditability

- ☐ `auth_events` table: `id, user_id (nullable), event (login|login_failed|logout|password_change|role_change), context (json), ip, ua, occurred_at`. Insert-only; no update/delete from app. (BL)
- ☐ Log rotation on Hostinger — daily channel, 14 days retention. (DO)
- ☐ Logs never contain plaintext passwords, tokens, or session ids (see H redaction). (BL)
- ☐ Log lines with PII use structured fields so we can redact on export. (BL)

## N. Livewire-specific hardening

- ☐ Livewire 3 `#[Locked]` attribute used on every identifier passed to a component (`$flag`, `$flagId`, `$userId`, `$sport`). (FE)
- ☐ No Livewire component accepts a role-carrying property from the URL query string. (FE)
- ☐ `wire:model` never bound to a model attribute that includes `is_owner`, `subscription_status`, or foreign-key user references. (FE)
- ☐ Wire endpoint (`/livewire/update`) inherits `web` middleware → CSRF + session; verified by test. (BL + TA)
- ☐ Wire payload inspected in a subscriber-logged-in session for `/pick` — assert no owner-only fields present. (SL + TA)

## O. Phase 4 pre-wire (webhook readiness — do not implement now, design confirmed now)

- ☐ Route `POST /webhooks/whop` placeholder returns 404 in Phase 1 (do not expose until Phase 4). (BL)
- ☐ Table `webhook_events (id, provider, event_id UNIQUE, signature, payload_json, verified_at, processed_at)` migration drafted in Phase 1 for later use. (BL)
- ☐ `WHOP_WEBHOOK_SECRET` slot present in `.env.example`; empty in Phase 1. (DO)

## P. Pre-release verification (belt-and-braces before Gate 14 pass)

- ☐ `curl https://scoutedge.tld/.env` → 404/403.
- ☐ `curl https://scoutedge.tld/storage/logs/laravel.log` → 404/403.
- ☐ Trigger a deliberate 500 in prod (via a hidden `?force_500=1` test flag removed after) — verify no stack trace, no APP paths. Remove the flag after test.
- ☐ Log in as a fresh subscriber account and click every link/menu — assert nothing owner-only is reachable and no owner data appears in wire payloads (DevTools → Network → Fetch/XHR).
- ☐ Log in as owner and confirm all owner surfaces work end-to-end.
- ☐ `composer audit` + `npm audit` clean on the release commit.
