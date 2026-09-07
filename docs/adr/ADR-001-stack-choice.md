# ADR-001 — Stack choice: Laravel 12 + Livewire 3 + MySQL 8

Owner: chief-architect (Sophia) | Status: accepted
Date: 2026-09-07 | Deciders: founder (Daniel), chief-architect (Sophia), cto (Victor at Gate 4)

## Context

The Scouting Log needs a working web app in the founder's hands before NBA opening
night (Oct 22, 2026) so that the season's first flags can be logged into the real
system rather than a notebook. The forces:

- **Solo builder.** Daniel is the only developer. He has working PHP experience and no shipped Python or long-lived Node/SSR project.
- **Hosting is already paid for.** Digistudios24's other project runs on Hostinger shared hosting; Daniel wants ScoutEdge on the same account.
- **Auth + persistent state are required from day one.** A flag logged tonight must be there tomorrow, and Phase 2 will add subscriber accounts.
- **UI is reactive but not real-time.** Verdict taps update a card; filters re-sort a list; no live sports feed and no chat/collab surfaces.
- **Speed-to-launch beats optionality.** Every week of infrastructure yak-shaving is a week of missed flags.

The founder pre-decided the stack. This ADR records the reasoning so future
maintainers understand why alternatives were declined.

## Options considered

| Option | Pros | Cons | Cost/risk |
|---|---|---|---|
| **A (chosen) — Laravel 12 + Livewire 3 + Blade + Tailwind + MySQL 8, Pest for tests** | Founder already writes PHP; Breeze scaffolds auth in a day; Livewire gives reactive UI with zero SPA build overhead; runs natively on Hostinger shared hosting; MySQL is Hostinger's default, no infra ADR needed; Pest is fast and expressive | Server round-trip per interaction (mitigated by `wire:model.blur`); Livewire's payload can grow if components are large; smaller ecosystem than React for prebuilt UI kits | Low. Same skill floor as founder's other project. |
| B — Django 5 + HTMX + Postgres | Excellent ORM, admin gives free CRUD, HTMX matches the "no SPA" story | Founder is not a Python developer; unfamiliar packaging, migrations, deployment story; Hostinger's Python support is second-class | High learning-curve risk against a hard Oct 22 date |
| C — Next.js (App Router) + Postgres + NextAuth on Vercel | Fits the design bundle's originally-drafted stack; strong DX; edge-friendly | Requires a long-running Node runtime — Hostinger shared hosting can't provide it; forces a move to Vercel + Neon/Supabase and a second hosting bill; SPA build/hydration adds tooling weight for one developer | Moves us off already-paid infrastructure; two more vendors to babysit |
| D — Static site (Astro/11ty) with client-only storage | Zero server cost; trivial deploy | Cannot support Phase-2 subscriber accounts, cannot persist across devices, cannot host the pick card behind a paywall | Kills Phase 2 before it starts |

## Decision

Build ScoutEdge as a Laravel 12 modular monolith with Livewire 3 + Blade for the UI
and MySQL 8 for storage, because it is the only option that (a) matches the sole
developer's existing skills, (b) runs unchanged on the Hostinger account we already
pay for, and (c) supports the Phase 2 subscriber flow without a rewrite.

## Consequences

- **Positive:** No new runtime, no new hosting bill, no SPA build to debug at 11 pm before opening night. Breeze + Livewire gets the three v1 screens shippable in days, not weeks. Standard Laravel patterns mean any future contract dev can join without a bespoke stack briefing.
- **Positive:** Testing story is settled — Pest + Laravel's HTTP/Livewire test helpers cover the flag lifecycle end-to-end without a browser driver in CI.
- **Negative / accepted trade-offs:** Every reactive UI interaction is a server round-trip. We accept this and mitigate with `wire:model.blur`, `wire:model.debounce.400ms`, and by keeping Livewire components small and per-screen.
- **Negative / accepted trade-offs:** No WebSocket / broadcast layer, so any future feature needing push (live game feeds, multi-user collaboration) will force this ADR to be revisited.
- **Follow-up tasks created:** devops-lead sets up the Hostinger Git deployment target (ADR-002); frontend-lead builds the Blade/Livewire component set from the design tokens (not from the bundle's React HTML); data-architect drafts the `flags` schema for Gate 5.

## Revisit trigger

Re-evaluate this ADR when **any one** of the following is true:

- We adopt a feature that requires server-push to the browser (live scoreboards, real-time collaboration).
- Sustained pick-card traffic exceeds ~5 req/s or Hostinger begins CPU-throttling the app.
- The team grows past one full-time developer and a second engineer prefers a different stack — at that point re-cost the switch against the new team's skills.
- Livewire component payloads or round-trip latencies force us into workarounds that make the code less clear rather than more.
