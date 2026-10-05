# AUTH_HARDENING

Pre-launch hardening of the ScoutEdge auth surface. All of this ships before
`invite_required` is flipped to false and the public signup form goes live.

The code lives in `app/Livewire/Forms/LoginForm.php`,
`resources/views/livewire/pages/auth/*.blade.php` (Volt components), `routes/auth.php`,
`routes/web.php`, and `app/Models/User.php`.

## 1. Rate limits in effect

Every auth action goes through Laravel's `RateLimiter` facade inside the Volt
component (not route middleware). Volt POSTs never hit the Volt route itself —
they go through `/livewire/update` — so route-level `throttle` would miss them.
The pattern Breeze ships with on `LoginForm::authenticate()` is reused in each
component: check `tooManyAttempts`, fire a `Lockout` event, throw a
`ValidationException` with the translated `auth.throttle` message, then
`RateLimiter::hit($key, 60)`.

| Endpoint / action                     | Limit            | Key                                   | Where enforced |
|---------------------------------------|------------------|---------------------------------------|----------------|
| POST login                            | 6 / minute       | `lower(email)` + `IP`                 | `LoginForm::ensureIsNotRateLimited()` |
| POST register                         | 3 / minute       | `register|<IP>`                       | `register.blade.php` → `register()` |
| POST forgot-password (send link)      | 3 / minute       | `password-request|<IP>`               | `forgot-password.blade.php` → `sendPasswordResetLink()` |
| POST reset-password (submit new pw)   | 3 / minute       | `password-reset|<IP>`                 | `reset-password.blade.php` → `resetPassword()` |
| POST resend verification notification | 3 / minute       | `verification-send|<user id>`         | `verify-email.blade.php` → `sendVerification()` |
| GET  `/verify-email/{id}/{hash}`      | 6 / minute       | default (IP) via `throttle:6,1`       | `routes/auth.php` (Breeze default; unchanged) |

Login throttle was bumped from Breeze's default of 5 to 6 to match the
hardening checklist spec. All other limits are new.

Lockout messages render through `<x-input-error />` on the same field each
form already surfaces, so the user sees "too many attempts, try again in N
seconds" without a layout change.

## 2. Email verification

### What was already there
- `email_verified_at` column exists (`database/migrations/0001_01_01_000000_create_users_table.php`).
- `UserFactory::unverified()` state and the Breeze `tests/Feature/Auth/EmailVerificationTest.php` were in place.
- `verify-email.blade.php` resend screen + `App\Http\Controllers\Auth\VerifyEmailController` + the `signed`+`throttle:6,1` signed-URL route in `routes/auth.php` were in place.
- `event(new Registered($user))` is dispatched inside `register.blade.php`.

### What was missing
`User` did NOT implement `Illuminate\Contracts\Auth\MustVerifyEmail`
(the interface import was commented out). That meant the framework's auto-registered
`SendEmailVerificationNotification` listener saw `$user instanceof MustVerifyEmail === false`
and silently did nothing when `Registered` fired. No verification mail was ever sent.

### What was wired
- `app/Models/User.php` now `implements MustVerifyEmail`. The `Registered`
  event's framework listener auto-fires `sendEmailVerificationNotification()`
  on it, which queues `Illuminate\Auth\Notifications\VerifyEmail`.
- `routes/web.php` subscriber group now reads
  `->middleware(['auth', 'verified', 'subscriber.active'])`. Owner routes
  (`/flags/*`, `/stats`, `/today`, `/yesterday`, `/watchlist`, `/parlay-builder`,
  `/matchups`, `/edges`, `/backtest`) and `/onboarding` and `/dashboard`
  intentionally do NOT carry `verified` — Daniel (role=owner) and any future
  owner account can keep using the scouting instrument without clicking the
  verification link. Only the Phase-4 Whop subscriber Pick Card is gated.
- The signed verification link, Volt `/verify-email` resend screen, and
  `verification.verify` endpoint were already correct and are unchanged.

### End-to-end flow
1. User registers → `event(new Registered($user))` → verification mail queued.
2. User lands on `/dashboard` (owner → `/flags`, verified+active subscriber → `/pick`).
3. Unverified subscriber hitting `/pick` is redirected by `verified`
   middleware to `/verify-email`, where they can resend (throttled 3/min).
4. Clicking the mailed signed URL hits `verification.verify`, flips
   `email_verified_at`, dispatches `Verified`, redirects to
   `/dashboard?verified=1`.

## 3. Password reset

Already present in `routes/auth.php` (`password.request`, `password.reset`)
and in both Volt views (`forgot-password.blade.php`, `reset-password.blade.php`).
The views are brand-styled already (`<x-eyebrow color="green">`, `bg-canvas`
via `layouts.guest`, JetBrains Mono + Space Grotesk from the shared head).
Only rate limiting was added. The underlying `Password::sendResetLink()` and
`Password::reset()` facade calls remain Breeze's stock implementation.

## 4. Login / register visual check

Both Volt views use `layouts.guest`, which sets `<html class="dark">`,
`bg-canvas` (`#05070E`), Space Grotesk + JetBrains Mono from Google Fonts,
and the ScoutEdge logo header. The forms themselves use
`<x-text-input>`, `<x-primary-button>`, `<x-eyebrow>`, and brand color
tokens (`text-green`, `text-text-mid`, `decoration-border-soft`). No visual
work needed.

## 5. Gotchas

- **Hostinger shared mail quotas.** Verification mail goes through whatever
  `MAIL_MAILER` is set to in `.env` on prod. Hostinger's shared SMTP caps
  outbound at a few hundred per hour per domain. When public signups go live
  this is the single most likely failure mode. Options when it hits:
  (a) move to a transactional provider (Postmark / Resend / SES) and update
  `.env` only — no code change needed, Laravel's mailer is config-driven;
  (b) queue `VerifyEmail` and pace it (we already queue `Queued*`
  notifications; `VerifyEmail` extends `Notification` + `ShouldQueue` is NOT
  on it by default, so right now it ships synchronously inside the HTTP
  request). If/when (b) becomes necessary, add `ShouldQueue` to a custom
  verification notification and bind it via
  `VerifyEmail::toMailUsing(...)` in `AppServiceProvider`.
- **RateLimiter in tests.** `phpunit.xml` pins `CACHE_STORE=array` so the
  limiter state resets between tests. Nothing to do, but keep that in mind
  if we ever flip the test cache driver.
- **Owner bypass of `verified`.** Chosen deliberately — Daniel's account
  predates `MustVerifyEmail` and the scouting instrument must not lock him
  out. Any future owner account that registers through `/register`
  (requires `invite_required=false`) will receive a verification mail but
  will NOT be forced to click it. If we ever want to tighten that, add
  `verified` to the `'auth', 'owner'` middleware group in `routes/web.php`.
- **Login throttle key = email + IP.** This is Breeze's default and is
  retained. Two users behind the same NAT can lock each other out only if
  they try the same email, which is the desired behavior for credential
  stuffing defense.
