# ScoutEdge — Owner & Subscription Management (Ops Procedure)

**Owner:** security-lead (Aisha)
**Audience:** the founder (Daniel).
**Applies until:** Phase 4, when the Whop webhook automates subscription flips. Owner promotion stays artisan-only forever.

These are the three artisan commands that manage privileged state. They are the **only** paths that may write `is_owner` or `subscription_status`. No HTTP route, form, or Livewire action does so. Run them over Hostinger SSH.

Every invocation appends a row to `auth_events` (immutable) with the old and new state, the CLI user, and a timestamp.

---

## 1. Promote a user to owner

```
php artisan users:make-owner {email} [--force]
```

**When to run**
- **Phase 0, once:** immediately after Daniel registers his account on the freshly deployed site, to grant himself owner rights.
- Rarely thereafter — the product is single-owner in Phase 1 and Phase 2. Do not use this to grant subscriptions.

**What it does**
- Looks up the user by email.
- Prints `id, email, created_at, current is_owner, current subscription_status`.
- Prompts `Type "yes" to promote to owner:` (skip with `--force` for scripting).
- Sets `is_owner=1`. Does **not** touch `subscription_status`.
- Writes an `auth_events` row: `event=role_change`, `context={from:{is_owner:0},to:{is_owner:1}}`.

**Safety**
- If the email does not exist: exits non-zero, prints nothing about whether the email was found (avoids enumeration in shared shell scrollback).
- Refuses if there is already another `is_owner=1` user — single-owner invariant. Override requires `--allow-multiple-owners` **and** a written approval from security-lead.

---

## 2. Activate a paid subscription (Phase 2 manual flow)

```
php artisan users:activate-subscription {email} [--force]
```

**When to run**
- Phase 2 launch, and any time after, when a user has paid via Whop but the automated webhook is not yet wired (Phase 4).
- After confirming payment in the Whop dashboard — never on trust.

**What it does**
- Looks up the user by email.
- Prints `id, email, current subscription_status`.
- Prompts confirmation.
- Sets `subscription_status='active'`. Leaves `is_owner` untouched.
- Writes an `auth_events` row.

**Safety**
- Refuses on a user with `is_owner=1` (owner does not need a subscription; refusal prevents typo-promoting the owner into a data-inconsistent state).
- Refuses if `subscription_status` is already `active` — no-op with clear message.

---

## 3. Cancel a subscription

```
php artisan users:cancel-subscription {email} [--reason=""] [--force]
```

**When to run**
- User requests cancellation, refund granted, chargeback, or any policy revocation.
- When Whop reports a failed renewal in Phase 2 and you have decided not to grace-period them.

**What it does**
- Looks up the user by email.
- Prints current state.
- Prompts confirmation.
- Sets `subscription_status='cancelled'`. The `/pick` route will return a paywall page on their next request. Their existing session is not force-killed; they may still see the site but not paid content.
- Writes an `auth_events` row including `--reason` if provided.

**Safety**
- Refuses on `is_owner=1` (same reason as activate).
- Idempotent — cancelling an already-cancelled user is a no-op.

---

## What none of these commands do

- They do **not** create users. Users register themselves through `/register`.
- They do **not** send email. Notifying the user of activation/cancellation is a separate flow (not built in Phase 1).
- They do **not** refund money. Handle refunds in the Whop dashboard first, then run `users:cancel-subscription`.
- They do **not** delete users. Account deletion is a user-initiated action (Profile → Delete) except for the owner, who cannot self-delete via UI and would use a separate `users:delete` command (not defined here).

## Access to run these commands

- SSH to Hostinger via key-based auth only (no password logins).
- 2FA enabled on hPanel.
- Only Daniel's key on the account.
- If ever a second operator is added, coordinate with security-lead first — every new SSH key is a new attack path to owner promotion.

## When Phase 4 lands

- `users:activate-subscription` and `users:cancel-subscription` remain available as break-glass tools; the Whop webhook becomes the primary path.
- `users:make-owner` remains the **only** path to owner. The webhook will never write `is_owner`.
