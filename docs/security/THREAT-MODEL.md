# ScoutEdge — Threat Model (STRIDE)

**Owner:** security-lead (Aisha)
**Status:** Draft — Gate 4
**Scope:** Phase 1 (owner-only log, manual role management) + Phase 2 (paid subscribers see Daily Pick Card via Whop).
**Stack under review:** Laravel 12 + Livewire 3 + MySQL, deployed on Hostinger shared hosting.
**Related docs:** `PERMISSION-MATRIX.md`, `HARDENING-CHECKLIST.md`, `OWNER-MGMT.md`.

---

## 0. Trust boundaries

```
[Public internet]
    |
    v
[Hostinger shared PHP-FPM] ---- shared filesystem with other tenants (untrusted neighbors)
    |
    v
[Laravel app]  --(mysqli)--> [MySQL — shared instance, our schema only]
    |
    +--(session store)------> [MySQL sessions table]
    |
    +--(webhook receiver, Phase 4)---> [Whop / Stripe]
```

Actors:

| Actor | Trust | Auth |
|---|---|---|
| **Guest** | untrusted | none — public pages + login only |
| **Subscriber** (Phase 2+) | low-trust; paying customer | email + password |
| **Owner** (Daniel) | high-trust; sole content producer | email + password + explicit `is_owner=1` flag set by artisan |
| **Whop webhook** (Phase 4) | untrusted transport, trusted only after HMAC verify | shared secret + signature header |
| **Hostinger shared tenant** | hostile neighbor on same box | filesystem isolation only |

**Data classes.** Flags/observations = business-confidential (owner IP; the whole product's value). Auth credentials = confidential. Session tokens = confidential. Stats derivatives = confidential (subscriber MUST NOT see them). Daily Pick Card = paid content (subscribers see, guests don't).

**#1 risk category, restated up-front:** cross-tenant leakage — a subscriber (or a guest) obtains the owner's flag log, Active Flags dashboard, Personal Stats, or the verdict UI through URL guessing, unscoped queries, or a Livewire component that ships owner-only props to the wire. If this happens, the product is dead. Every other threat below is secondary.

---

## 1. Surface: Authentication (Breeze — login, register, password reset)

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **S**poofing | Credential stuffing against publicly marketed login | High | Owner account takeover = total product compromise | Per-IP + per-email throttle on `login` (5/min IP, 5/15min email); generic error text; HIBP breach check on register + password change (Phase 1.5) | backend-lead |
| **S** | Session fixation — attacker plants session id then victim logs in | Low | Full account takeover | Laravel regenerates session id on login by default — **verify with test** | backend-lead + test-automation |
| **S** | Password reset token leaks via referer / logs | Low | Account takeover | Token in query string is Laravel default; ensure `Referrer-Policy: same-origin`; reset tokens expire ≤ 60 min | backend-lead |
| **T**ampering | Mass-assignment on register (`is_owner=1` in POST body) | Med | Privilege escalation to owner | `$fillable` on User must exclude `is_owner`, `subscription_status`; enforced by policy + factory test | backend-lead |
| **R**epudiation | Owner denies logging a flag; no audit trail | Low (single-user) | Low in Phase 1; matters in Phase 2 for dispute with subscriber | Login + role-change audit log table (`auth_events`) written by `users:*` artisan commands and by Login/Logout listeners | backend-lead |
| **I**nfo disclosure | User enumeration via login error text or timing | Med | Attacker builds target list | Uniform "these credentials do not match our records" message; constant-time compare (framework default) | backend-lead |
| **I** | Password reset reveals whether an email is registered | Med | Enumeration | Always return "if the email exists, a link has been sent" | backend-lead |
| **D**oS | Login endpoint hammered → PHP-FPM exhaustion (shared hosting has small worker pool) | High | Site down for owner | Rate limit at Laravel layer (throttle middleware) — Hostinger has no L7 WAF we control | backend-lead |
| **E**oP | Register form grants owner or active-subscriber status | Med | Free access to paid content / total takeover | `RegisterController` MUST hard-code `is_owner=0`, `subscription_status='none'`; covered by feature test | backend-lead + appsec-reviewer |

---

## 2. Surface: Role gate (owner vs subscriber vs guest) — the #1 risk surface

Sensitive routes/components in scope: `/flags` (Daily Flag Log), `/flags/active` (Active Flags dashboard), `/stats` (Personal Stats), verdict actions (Hit/Miss on a Flag), `/pick` (Daily Pick Card — subscriber & owner).

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **S**poofing | Subscriber crafts a request with a forged owner cookie or JWT-ish header | Low | Full owner access | Sessions server-side in MySQL; no JWT; no client-trusted role claims | backend-lead |
| **T**ampering | Livewire component receives `$flag` as a public property and re-hydrates on wire — subscriber tampers with `flag.user_id` on the round trip | **High** | Subscriber reads/writes owner's flags | All model bindings via authorization in `mount()`; policies on `updated`/`hydrate`; never expose `Flag` as a public wire property without `#[Locked]`; enforced by convention + appsec review | backend-lead + appsec-reviewer |
| **R**epudiation | Owner marks Hit/Miss then denies it; subscriber sees a stat that never existed | Low Ph1, Low Ph2 | Trust hit | **DB-level audit only per SSoT (ADR-003 + BR-001 + BR-005):** the flag row's `updated_at` and `verdict_date` are the audit anchors. A separate `flag_verdicts` append-only table is **explicitly REJECTED** — it would violate ADR-003 (verdicts are field updates on the flag row, never child rows) and BR-001 (single row per flag is authoritative). Phase 2 revisit only if a subscriber-trust incident actually occurs. | backend-lead |
| **I**nfo disclosure — cross-tenant | **Subscriber visits `/flags`, `/flags/active`, `/stats`, `/flags/{id}` by URL guessing and sees the owner's data** | **High** | **Product-ending — the whole promise is that subscribers see only the pick card** | (a) Route middleware `owner` on every owner-only route; (b) `FlagPolicy::view` requires `flag.user_id == auth()->id()`; (c) `Flag` model has global scope `->where('user_id', auth()->id())` for non-owner requests — but **the safer pattern is to NEVER call `Flag::all()`; always `auth()->user()->flags()`**; (d) Livewire components in `App\Livewire\Owner\*` namespace refuse to mount for non-owners; (e) appsec Gate 14 must grep for `Flag::` static calls | backend-lead + appsec-reviewer |
| **I** | Personal Stats endpoint returns owner's aggregate numbers to subscriber | High | Product-ending | Stats query is `auth()->user()->flags()->...`; `/stats` route behind `owner` middleware; no `user_id` param accepted from client | backend-lead |
| **I** | Livewire wire payload contains owner-only fields (e.g. Pick Card view leaks `observation`, `confidence`, `expires_at` to subscribers who should see only the surfaced pick) | **High** | Leaks the reasoning behind the pick — devalues the paid product | Pick Card component MUST project a `PickCardDto` with only public fields (`sport`, `player`, `pick_summary`, `confidence_bucket`); never pass a raw `Flag` model into the subscriber view; **appsec must diff the wire payload in a subscriber session** | frontend-lead + appsec-reviewer |
| **I** | Debug/error page shows SQL with `user_id` values | Med | Data leak to whoever triggers the error | `APP_DEBUG=false` in prod (double-guard in `AppServiceProvider::boot()`); custom 500 page | devops + backend-lead |
| **D**oS | Subscriber floods verdict endpoint to skew stats or lock owner's DB rows | Low | Data corruption; slow DB | Verdict action allowed only for owner (policy); throttle 30/min anyway | backend-lead |
| **E**oP | Subscriber's account flag flipped to `is_owner=1` via any writable path | Low if `$fillable` correct; catastrophic if not | Full takeover | Only artisan `users:make-owner` may set `is_owner`; no route, no Livewire action, no policy grants write to that column; feature test asserts a subscriber PUT to `/profile` cannot alter role | backend-lead + appsec-reviewer |
| **E**oP | Subscriber whose `subscription_status='cancelled'` still sees the Pick Card | Med (Phase 2) | Revenue leak | Gate checks BOTH `is_subscriber` AND `subscription_status IN ('active','trialing')`; nightly job sweeps expired-but-not-flipped rows | backend-lead |

**Highest-value queries that MUST be user-scoped (grep-list for Gate 14):**
- `Flag::` — any static call is a defect candidate
- `DB::table('flags')` — any raw query on flags
- `->flags()` should be reachable from `$user` only, not global
- Stats aggregations (hit rate, streaks, by-sport, by-window) — every one must include `WHERE user_id = ?`
- Daily Pick selection query — MUST filter to `owner_user_id` explicitly, not "the current user's flags"; a subscriber requesting the pick is asking for **the owner's** flag surfaced as a pick

---

## 3. Surface: Session storage in MySQL (Hostinger constraint)

We cannot use Redis on shared hosting; `SESSION_DRIVER=database`.

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **S** | Session fixation across login | Low | Takeover | `session()->regenerate()` on login (framework default — verify) | backend-lead |
| **T** | Attacker with DB read alters `sessions.payload` to inject `is_owner=1` into session | Very Low (needs DB access) | Full takeover | Sessions payload is serialized+signed with APP_KEY — signature verified on unserialize; rotate APP_KEY on any suspected DB compromise | backend-lead |
| **I** | `sessions` table readable via a SQLi elsewhere → session hijack | Low (Eloquent parameterizes) | Takeover | All queries via Eloquent/QB; ban raw string concat; add SQLi tests to CI (static + a couple of dynamic) | backend-lead |
| **I** | Session cookie leaks over HTTP or via JS | Med | Takeover | `secure=true`, `httponly=true`, `samesite=lax`, `SESSION_ENCRYPT=true`, HSTS via Hostinger | devops |
| **D** | Sessions table grows unbounded → slow queries | High over time | Site slowdown | `SESSION_LIFETIME` = 120 min; sweep job (Laravel scheduler `sessions:prune`) daily | backend-lead |

---

## 4. Surface: Manual role promotion (Phase 1 artisan commands)

`users:make-owner {email}`, `users:activate-subscription {email}`, `users:cancel-subscription {email}` — run over Hostinger SSH.

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **S** | Someone else runs these commands (SSH compromise) | Low | Full account takeover / free subscription grants | SSH key-only login on Hostinger, 2FA on hPanel; commands write to `auth_events` with `executed_by=cli`, `terminal_user=$_SERVER['USER']`, timestamp | founder + devops |
| **T** | Typo — wrong email promoted to owner | Med | Wrong user gets full access | Commands print target user's `id`, `email`, `created_at`, current role → require typed `yes` confirmation (or `--force` for scripting); log both old and new state | backend-lead |
| **R** | Founder denies granting a subscription | Low | Dispute | Every command appends to `auth_events` (immutable); include argv, user id, before/after | backend-lead |
| **I** | Command output on shared TTY exposes emails in scrollback | Low | PII leak | Fine; owner runs on own machine | — |
| **E**oP | An HTTP route accidentally exposes the same functionality | Med (drift risk) | Remote privilege grant | These are **artisan-only**. No controller, no route, no Livewire action may set `is_owner` or `subscription_status`. Enforced by architectural test (Pest arch or a static grep) | backend-lead + appsec-reviewer |

---

## 5. Surface: Phase 4 webhook receiver (Stripe / Whop → auto-flip role)

Not built yet — designing the gate now so wiring is a small change later.

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **S** | Attacker POSTs `subscription.created` to `/webhooks/whop` and grants themselves a subscription | **High** if unprotected | Free subscriptions at scale | HMAC-SHA256 signature verification on every webhook using provider's shared secret; reject on mismatch **before** any handler runs; secret in `.env`, not code | backend-lead |
| **T** | Replay of a real webhook flips a cancelled account back to active | Med | Revenue leak | Reject if `signature.timestamp` > 5 min old; store `event_id` in `webhook_events` with unique index — duplicate = 200 no-op (idempotency) | backend-lead |
| **T** | Handler processes event partially, retries on 500 double-charge stat updates | Med | Data drift | Idempotency key on the effect (e.g. `subscription_activations.event_id UNIQUE`); wrap in DB transaction | backend-lead |
| **R** | Provider disputes a webhook was ever sent | Low | Support burden | Persist raw payload + headers + verify-result in `webhook_events` for 90 days | backend-lead |
| **I** | Webhook payload contains PII that ends up in error logs | Med | PII in logs | Redact `email`, `customer_id`, `payment_method` in the logger's context processor | backend-lead |
| **D** | Provider retries a slow endpoint → PHP-FPM starvation | Med | Site down | Endpoint MUST return 200 in < 500ms: verify sig, insert `webhook_events` row, enqueue job, return. All effect work happens in the queue | backend-lead |
| **E**oP | Webhook flips arbitrary `user_id` to owner because `customer_id → user_id` mapping is guessed | Med | Owner impersonation | `whop_customer_id` is a column on `users`, populated **only** at first successful checkout return-URL flow where the session's authenticated user id is known; webhook never creates users, only updates existing ones matched by `whop_customer_id`; unknown customer = log + 200 | backend-lead |

**Design decision to bake in now:** the column that the webhook writes is `subscription_status`, never `is_owner`. Ownership can never be granted by a webhook, only by artisan run by the founder. This survives any future webhook bug.

---

## 6. Surface: Shared-hosting exposure (Hostinger)

| STRIDE | Threat | Likelihood | Impact | Mitigation | Owner |
|---|---|---|---|---|---|
| **I** | `.env` served as static file if placed under webroot | Med | Full compromise (APP_KEY, DB creds, Whop secret) | Deploy layout: app in `~/private_scoutedge/`, only `public/` symlinked to `~/public_html/`; `.env` in `~/private_scoutedge/` — outside webroot; verify with `curl https://.../.env` on release checklist | devops |
| **I** | `storage/logs/laravel.log` served as static | Low | PII / stack traces leaked | Same layout — `storage/` outside webroot; add `.htaccess` deny as belt-and-braces | devops |
| **I** | Shared PHP-FPM tenant reads our files via traversal / symlink attack | Low | Source + creds disclosure | `chmod 750` on app dir; `640` on `.env`; `775` on `storage/` and `bootstrap/cache/` only (user + www-data); rely on Hostinger's per-account isolation but do not assume it's perfect | devops |
| **I** | Debugbar / Telescope enabled in prod | Med (drift risk) | Query + auth data leaks | `APP_DEBUG=false`; hard guard in `AppServiceProvider::register()`: `if (app()->environment('production') && config('app.debug')) { throw }`; Debugbar in `require-dev` only | backend-lead |
| **I** | 500 error shows stack trace | High if `APP_DEBUG=true` slips through | Full paths, DB creds in stack | Custom `App\Exceptions\Handler::render()` returns a redacted 500 page in prod regardless of debug flag | backend-lead |
| **T** | Shared PHP version bump breaks security assumptions (e.g. session handler change) | Med | Session loss or leak | Pin `php` platform version in `composer.json`; devops subscribes to Hostinger PHP EOL notices | devops |
| **D** | Neighbor tenant consumes shared CPU → our site is slow | High | UX degradation, not a security event | Not our threat surface to fix; SLO acknowledged in ARCHITECTURE | sre |
| **I** | HTTPS not enforced | Low (Hostinger auto-cert) | Session cookie over HTTP | `URL::forceScheme('https')` in prod; HSTS header `max-age=31536000; includeSubDomains` | devops |

---

## Consolidated top-3 mitigations that gate the build

1. **Every owner-only route AND every owner-only Livewire component AND every flags query is user-scoped.** No `Flag::all()`, no `Flag::find($id)` without a policy check. Enforced by (a) policy, (b) global scope, (c) `owner` middleware, (d) appsec grep at Gate 14, (e) a subscriber-session feature test that asserts 403/404 on every owner route.
2. **`is_owner` and `subscription_status` are writable ONLY by artisan commands.** Not `$fillable`. Not exposed on any form, route, Livewire action, or API. Architectural test enforces.
3. **Phase 4 webhook has HMAC verify + 5-min timestamp window + event-id idempotency + response < 500ms + only writes `subscription_status` (never `is_owner`), and only for `users` matched by a pre-existing `whop_customer_id`.**

---

## Open questions for the founder

1. **Password reset in Phase 1?** Given single-owner in Phase 1, do we need Breeze's password reset flow live at launch, or delay until Phase 2 registrations open? (Removing it reduces attack surface.)
2. **Public register endpoint in Phase 1?** If nobody but Daniel can log in productively, do we hide `/register` behind a feature flag until Phase 2? Recommended: yes.
3. **HIBP breach check on register — Phase 1 or Phase 2?** Adds an outbound HTTP dep; recommended Phase 2 when public sign-ups open.
4. **Audit log retention** — `auth_events` and `webhook_events`: 90 days, 1 year, or forever? Affects DB size on Hostinger.
