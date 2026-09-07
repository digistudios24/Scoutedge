# ScoutEdge — Permission Matrix

**Owner:** security-lead (Aisha)
**Status:** Draft — Gate 8 (awaits cto approval)
**Deny by default:** any action not listed below is denied. An unmapped route is a bug — appsec Gate 14 will fail the build.

## Roles

| Role | Definition | How set |
|---|---|---|
| **guest** | Not logged in. | Default. |
| **subscriber** | Logged-in user with `is_owner=0` AND `subscription_status IN ('active','trialing')`. | Set by `users:activate-subscription` (Phase 2), later by Whop webhook (Phase 4). |
| **owner** | Logged-in user with `is_owner=1`. Sole content producer. | Set only by `users:make-owner` artisan. |
| **subscriber-inactive** | Logged-in `is_owner=0` AND `subscription_status NOT IN ('active','trialing')`. Includes registered-but-never-paid, cancelled, past-due. | Default for any new registration. Also the state after `users:cancel-subscription`. |

Enforcement layers, in order of defence:
1. **Route middleware** (`auth`, `owner`, `subscriber.active`) — first gate.
2. **Livewire component authorization** in `mount()` — `abort_unless(...)`.
3. **Policy class** (`FlagPolicy`, `StatsPolicy`, `PickPolicy`) — invoked by `authorize()` on every action verb.
4. **Eloquent global scope** (`OwnerFlagsScope` binds `Flag` queries to `auth()->id()` unless explicitly bypassed by `withoutGlobalScope` in an admin context) — last-line net.

Every sensitive action is enforced at layer 1 AND layer 3 minimum. Layer 4 is defence-in-depth.

## Matrix

Legend: **A** = Allow · **D** = Deny · **—** = N/A (not applicable to role).
`M:` = route middleware · `L:` = Livewire component authorization · `P:` = policy method · `S:` = Eloquent global scope.

| # | Action | Route / Component | guest | subscriber-inactive | subscriber (active) | owner | Enforcement |
|---|---|---|:-:|:-:|:-:|:-:|---|
| 1 | View landing page | `GET /` | A | A | A | A | (public) |
| 2 | Register account | `GET/POST /register` (feature-flagged in Phase 1) | A | — | — | — | `M:guest`; new users default `is_owner=0`, `subscription_status='none'` |
| 3 | Log in | `GET/POST /login` | A | A | A | A | `M:guest` for GET; throttled |
| 4 | Log out | `POST /logout` | D | A | A | A | `M:auth` |
| 5 | Password reset request | `POST /forgot-password` | A | A | A | A | `M:guest`; throttled; uniform response |
| 6 | Password reset submit | `POST /reset-password` | A | A | A | A | Token-bound; throttled |
| 7 | View own profile | `GET /profile` | D | A | A | A | `M:auth` |
| 8 | Update own name/email | `PATCH /profile` | D | A | A | A | `M:auth`; `$fillable` excludes `is_owner`, `subscription_status`, `whop_customer_id` |
| 9 | Update own password | `PUT /password` | D | A | A | A | `M:auth`; requires current password |
| 10 | Delete own account | `DELETE /profile` | D | A | A | **D** | `M:auth`; **owner cannot self-delete via UI** (guard rail — use artisan) |
| 11 | **Log a flag** | `POST /flags` + `Livewire\Owner\FlagLogForm` | D | D | **D** | A | `M:auth,owner`; `L:abort_unless($user->isOwner())`; `P:FlagPolicy@create` |
| 12 | **View own flag list (Active Flags dashboard)** | `GET /flags/active` + `Livewire\Owner\ActiveFlagsBoard` | D | D | **D** | A | `M:auth,owner`; `L:abort_unless owner`; `P:FlagPolicy@viewAny`; `S:OwnerFlagsScope` |
| 13 | **View a specific flag** | `GET /flags/{flag}` + `Livewire\Owner\FlagDetail` | D | D | **D** | A (only own) | `M:auth,owner`; `P:FlagPolicy@view` requires `$flag->user_id === $user->id`; route model binding + policy |
| 14 | **Edit a flag** (typo fix, pre-verdict only) | `PATCH /flags/{flag}` | D | D | **D** | A (only own, only status=active) | `M:auth,owner`; `P:FlagPolicy@update` |
| 15 | **Mark verdict Hit/Miss** | `POST /flags/{flag}/verdict` + `Livewire\Owner\VerdictButtons` | D | D | **D** | A (only own, only status=active) | `M:auth,owner`; `P:FlagPolicy@decide` |
| 16 | **Delete a flag** | `DELETE /flags/{flag}` | D | D | **D** | A (only own) | `M:auth,owner`; `P:FlagPolicy@delete`; audit-logged |
| 17 | **View own Personal Stats** | `GET /stats` + `Livewire\Owner\PersonalStats` | D | D | **D** | A | `M:auth,owner`; `L:abort_unless owner`; `P:StatsPolicy@viewOwn`; stats query uses `auth()->user()->flags()` |
| 18 | **View someone else's flags** | any `?user_id=…` param or guessed `/flags/{id}` | D | D | **D** | **D** | Endpoint does not accept `user_id`; `P:FlagPolicy@view` denies if `flag.user_id !== auth()->id()` for owner too (single-owner invariant) |
| 19 | **View someone else's stats** | any attempt | D | D | **D** | **D** (single-owner invariant) | `/stats` takes no user param; owner sees only own |
| 20 | **View Daily Pick Card** | `GET /pick` + `Livewire\PickCard` | D | D | A | A | `M:auth,subscriber.active` OR owner; `P:PickPolicy@view` returns true for `owner OR (subscriber AND status active/trialing)` |
| 21 | View Pick Card **history / reasoning / underlying flag** | any drill-down from `/pick` | D | D | **D** | A | Pick Card view receives a `PickCardDto` (public fields only: `sport, player, pick_summary, confidence_bucket, posted_at`) — never a `Flag` model. Owner has a separate `/pick/history` route behind `M:owner` |
| 22 | Access admin endpoints (there are none in Phase 1) | — | D | D | D | D | No admin UI exists; all admin ops via artisan |
| 23 | Run artisan commands | shell | — | — | — | — | Not an HTTP surface; SSH-gated by Hostinger |
| 24 | Receive webhook from Whop (Phase 4) | `POST /webhooks/whop` | A (unauthenticated by design) | — | — | — | HMAC verify BEFORE handler; failure = 401; idempotent by `event_id` |
| 25 | View `/telescope`, `/horizon`, `/debugbar` | any | D | D | D | D | Not installed in prod; if ever installed, `M:local-only` |

## Notes per role

### Guest
- Can hit only the public marketing surface, `/login`, `/register` (if feature flag on), password reset endpoints, and `/webhooks/whop`.
- Any attempt on `/flags/*`, `/stats`, `/pick`, `/profile` → redirect to `/login`.

### Subscriber-inactive (registered, not paying)
- Same as guest for content routes — cannot see the Pick Card.
- Sees a paywall page at `/pick` explaining status and linking to Whop checkout.
- Can manage own profile and password. Can self-delete.

### Subscriber (active)
- **Sees `/pick` and only `/pick`.** Every other content surface returns 403 (not 404 — we want the surface to be *known-forbidden*, not *seem to not exist*, because subscribers know from the sales page that the owner has a log and stats).
  - Design decision: use 403 with a generic "This area is for the log owner only" page. Do not confirm or deny that a specific flag id exists.
- Cannot access `/flags/*`, `/stats`, `/flags/{id}`, verdict UI, or the FAB "log flag" action.
- Cannot pass `user_id` to any query string, form, or Livewire component (all such properties are `#[Locked]` or absent).

### Owner (Daniel, single-owner invariant in Phase 1 & 2)
- Full access to `/flags/*`, `/stats`, `/pick`, `/pick/history`.
- Sees only their own data (redundant guard — there is only one owner — but keeps the code correct if a second owner is ever added).
- **Cannot self-delete via UI** (see action #10).

### Deny-by-default rule
Any route added later that is not in this matrix is denied. To add a route:
1. Add the row here (PR to security-lead).
2. Then add the route.
Reverse order is a Gate 14 fail.

## Must-scope-by-user-id queries (guard-rail list)

Every one of the below must be user-scoped. Reviewer greps these patterns at Gate 14; any hit that is not user-scoped is a defect.

| Query intent | Correct pattern | Forbidden pattern |
|---|---|---|
| List active flags for the owner's dashboard | `$user->flags()->whereIn('status', ['active','expired'])->orderBy('expires_at')` | `Flag::whereIn('status', […])->…` |
| Load one flag for detail/edit/verdict | Route-model binding → policy `view/update/decide` → policy method compares `$flag->user_id === $user->id` | `Flag::find($id)` in a controller/component without policy call |
| Hit-rate aggregation | `$user->flags()->where('status','hit')->count()` / `$user->flags()->whereIn('status',['hit','miss'])->count()` | `Flag::where('status','hit')->count()` |
| By-sport / By-window / By-confidence breakdowns | `$user->flags()->selectRaw(...)->groupBy(...)` | `DB::table('flags')->selectRaw(...)->groupBy(...)` without `where user_id` |
| Trend sparkline (7-day rolling hit rate) | `$user->flags()->whereBetween('decided_at', ...)` | `DB::table('flags')->whereBetween(...)` |
| Streak calculation | `$user->flags()->latest('decided_at')` | `Flag::latest('decided_at')` |
| Daily Pick Card selection (Phase 2) | `User::owner()->firstOrFail()->flags()->where('status','active')->orderByDesc('confidence_weight')` — explicit owner scope, ignores the caller | `auth()->user()->flags()->…` (would return nothing for a subscriber!) or `Flag::…` |
| Session lookup | Handled by Laravel session driver | Never touch `sessions` table by hand |

**Note on the Pick Card query:** it is the only query in the app that intentionally reads the *owner's* flags on behalf of a *subscriber*. It MUST resolve the owner via `User::where('is_owner', 1)` and never via `auth()->user()`. The result MUST be mapped through `PickCardDto::fromFlag($flag)` before it leaves the model layer, projecting only public fields. Appsec must verify both.

## Change control
Changes to this matrix require security-lead approval; changes to enforcement layers (adding/removing middleware, policy, or scope) require security-lead + backend-lead. cto approves the matrix at Gate 8.
