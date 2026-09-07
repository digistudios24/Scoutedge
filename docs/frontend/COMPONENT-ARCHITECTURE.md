# ScoutEdge — Blade + Livewire Component Architecture

**Owner:** Chloe (frontend-lead)
**Reads:** `DESIGN-SYSTEM.md`, `design/design_handoff_scoutedge/README.md`
**Status:** Draft for review. Locks the component tree before any file is written.

---

## 1. Principles

- **Anonymous Blade components** for anything stateless and purely presentational
  (dots, labels, badges, tiles). File: `resources/views/components/scoutedge/*.blade.php`.
  Called with `<x-scoutedge.tier-dot tier="high" />`.
- **Livewire full-page components** for routed screens. One class per screen. All page
  data-fetching lives here. Namespaced `App\Livewire\ScoutEdge\`.
- **Livewire nested components** for stateful widgets inside a page (a card that owns
  Hit/Miss actions, a form). Emit events up, receive props down.
- **Layouts** wrap pages and inject fonts + `<html class="dark">` + shell chrome.
- **The FlagCard component is shared.** Same component, five variants. Do not fork.

Every screen must render all four states — loading / empty / error / success — inside
the Livewire component via `@switch($state)` blocks (see §5 template convention).

---

## 2. Hierarchy diagram

```
resources/views/
├── layouts/
│   ├── guest.blade.php               # marketing / auth screens; centered, no nav
│   ├── owner.blade.php               # authenticated founder shell + bottom nav
│   └── subscriber.blade.php          # paid-tier shell; pick-card only, no nav
│
├── components/
│   └── scoutedge/
│       ├── eyebrow.blade.php         # anonymous · uppercase 10px label
│       ├── tier-dot.blade.php        # anonymous · 6px colored dot (+ glow if selected High)
│       ├── metric-tile.blade.php     # anonymous · label + mono number (Logged/Decided/Pending)
│       ├── mono-number.blade.php     # anonymous · <span class="font-mono …">
│       ├── section-divider.blade.php # anonymous · eyebrow + optional pulse dot + hairline
│       ├── filter-chip.blade.php     # anonymous · single chip (active/inactive)
│       ├── sport-toggle-option.blade.php  # anonymous · one cell of the MLB/NBA/NFL toggle
│       ├── phone-status-bar.blade.php     # anonymous · "9:41" + battery/signal glyphs
│       ├── button-cta.blade.php      # anonymous · full-width green CTA
│       ├── delta-pill.blade.php      # anonymous · +3.2 up-triangle pill
│       ├── progress-bar.blade.php    # anonymous · 4px bar w/ animated width reveal
│       ├── sparkline.blade.php       # anonymous · SVG sparkline w/ end-marker + ring
│       ├── streak-strip.blade.php    # anonymous · 5-bar streak indicator
│       └── flag-card.blade.php       # anonymous shell (variant switch) — Livewire wraps for actions
│
└── livewire/
    └── scout-edge/
        ├── flag-log.blade.php        # Daily Flag Log screen
        ├── active-flags.blade.php    # Active Flags dashboard
        ├── personal-stats.blade.php  # Personal Stats screen
        ├── pick-card.blade.php       # Subscriber pick-card screen (later)
        ├── subscription-gate.blade.php   # Paywall interstitial (later)
        │
        ├── flag-card.blade.php       # nested · Hit/Miss actions wrap the anon shell
        ├── flag-form.blade.php       # nested · full form inside FlagLog
        └── stats-range-selector.blade.php  # nested · 30d/60d/90d segmented control

app/Livewire/ScoutEdge/
├── FlagLog.php
├── ActiveFlags.php
├── PersonalStats.php
├── PickCard.php
├── SubscriptionGate.php
├── FlagCard.php
├── FlagForm.php
└── StatsRangeSelector.php
```

### Composition (which page includes what)

```
guest.blade.php
  └─ <router content>
       └─ (login / signup / marketing — out of scope for this doc)

owner.blade.php
  ├─ <x-scoutedge.phone-status-bar />
  ├─ {{ $slot }}   ← page content
  └─ <nav>
       ├─ Board icon
       ├─ <x-scoutedge.button-cta variant="fab">+</x-scoutedge.button-cta>
       └─ Stats icon

FlagLog page (livewire full)
  ├─ <x-scoutedge.eyebrow>NEW FLAG</x-scoutedge.eyebrow>
  ├─ Title "File a read."
  ├─ Close button
  ├─ Timestamp row · <x-scoutedge.tier-dot tier="high" /> + text + "auto" tag
  └─ <livewire:scout-edge.flag-form />
       ├─ Sport toggle → 3× <x-scoutedge.sport-toggle-option />
       ├─ Player input
       ├─ Observation textarea + counter
       ├─ Confidence grid → 3× <x-scoutedge.tier-dot /> in tile
       ├─ Window grid → 3× tile with <x-scoutedge.mono-number size="2xl">
       └─ <x-scoutedge.button-cta>File Flag</x-scoutedge.button-cta>

ActiveFlags page (livewire full)
  ├─ Header eyebrow + title + urgent counter (mono-xl amber)
  ├─ Filter chips row → N× <x-scoutedge.filter-chip />
  ├─ <x-scoutedge.section-divider :pulse="true" color="amber">TODAY'S ATTENTION</...>
  ├─ 1× <livewire:scout-edge.flag-card variant="urgent" />
  ├─ 1× <livewire:scout-edge.flag-card variant="urgent-secondary" />
  ├─ <x-scoutedge.section-divider color="dim">IN WINDOW</x-scoutedge.section-divider>
  └─ N× <livewire:scout-edge.flag-card variant="in-window" />

PersonalStats page (livewire full)
  ├─ Header eyebrow + title
  ├─ <livewire:scout-edge.stats-range-selector />
  ├─ Headline hit-rate card
  │    ├─ <x-scoutedge.eyebrow>HIT RATE · 60d</x-scoutedge.eyebrow>
  │    ├─ <x-scoutedge.delta-pill value="+3.2" />
  │    ├─ <x-scoutedge.mono-number size="hero">27.4</x-scoutedge.mono-number>
  │    └─ 3× <x-scoutedge.metric-tile />  (Logged / Decided / Pending)
  ├─ <x-scoutedge.sparkline :points="$trend" />
  ├─ By Confidence table → 3× row (tier-dot + label + progress-bar + %)
  ├─ Split grid → 2× cells (By Sport / By Window)
  └─ <x-scoutedge.streak-strip :filled="4" :of="5" sport="MLB" />
```

---

## 3. Anonymous component props

| Component | Props | Notes |
|---|---|---|
| `eyebrow` | `color?='dim'` (`dim`, `green`, `amber`) | Uppercase 10px 0.14em |
| `tier-dot` | `tier` (`high`\|`medium`\|`watch`), `selected?=false`, `size?=6` | Glow shadow when `selected && tier=high` |
| `metric-tile` | `label`, `value`, `color?='text'` | Mono value 15px + label 10px |
| `mono-number` | `size` (`hero`\|`2xl`\|`xl`\|`lg`\|`md`\|`base`\|`sm`\|`xs`\|`nano`), `color?='text'` | Slot: number text |
| `section-divider` | `color` (`amber`\|`dim`), `pulse?=false` | Renders eyebrow + optional dot + hairline |
| `filter-chip` | `active?=false`, `href?`, `wire:click?` | Active = white bg, dark text |
| `sport-toggle-option` | `sport` (`MLB`\|`NBA`\|`NFL`), `active?=false`, `wire:click` | |
| `phone-status-bar` | (none) | Renders "9:41" + battery/signal SVG icons |
| `button-cta` | `variant?='primary'` (`primary`\|`fab`\|`ghost`), `disabled?=false` | `primary` = full width green, `fab` = 48×48 |
| `delta-pill` | `value` (signed number), `direction?='up'` | Green tint + tiny triangle |
| `progress-bar` | `percent` (0–100), `color` (`green`\|`amber`\|`watch`) | Animates from 0 on mount |
| `sparkline` | `points` (array of numbers), `color?='green'` | 320×70 SVG, dashed baseline, end marker |
| `streak-strip` | `filled` (0–5), `of?=5`, `sport?` | 5 vertical bars |
| `flag-card` (anon shell) | `variant`, `verdict?`, `showActions?=true`, `flag` (data) | Renders visual shell only — Livewire wrapper handles Hit/Miss wire:click |

---

## 4. FlagCard — the one shared component

FlagCard renders every place a flag is shown. Five visual variants, four verdict
states. **Do not fork it.** New places to show a flag = a new variant on this
component.

### Props

| Prop | Type | Values | Default |
|---|---|---|---|
| `variant` | string | `urgent` \| `urgent-secondary` \| `in-window` \| `decided` \| `pick-card` | required |
| `verdict` | string \| null | `null` \| `hit` \| `miss` \| `expired` | `null` |
| `showActions` | bool | true → render Hit/Miss buttons; false → read-only | `true` |
| `flag` | Flag DTO | id, sport, player, team, position, observation, confidence, window, daysLeft, createdAt | required |

### Variant matrix

| Variant | Where | Background | Accent stripe | Padding | Border | Layout |
|---|---|---|---|---|---|---|
| `urgent` | ActiveFlags · "Today's attention" | `linear-gradient(180deg,#1E1810,#141928)` | 3px amber left | 16px | `rgba(255,181,71,0.25)` | Two-row: player+meta then observation then Hit/Miss grid |
| `urgent-secondary` | ActiveFlags · secondary urgent | `slate` | 3px faded amber | 14px 16px | `border` | Single row w/ right-side day counter |
| `in-window` | ActiveFlags · regular list | `slate` | none | 14px 16px | `border` | Single row: dot + player + team + observation (truncate) + "Xd LEFT" |
| `decided` | Detail view / history | `slate` | none | 14px 16px | `border` | `in-window` + verdict badge in place of countdown |
| `pick-card` | Subscriber layout | `slate` w/ ambient green glow | 3px green left | 20px | `rgba(0,255,135,0.15)` | Single feature card, no actions, big observation |

### Verdict rules

- `verdict=null` → Hit/Miss buttons visible when `showActions=true`.
- `verdict=hit` → replace actions with a green "HIT" badge; card gets green-glow border tint.
- `verdict=miss` → replace actions with a red "MISS" badge; card fades to 60% opacity.
- `verdict=expired` → amber "EXPIRED" badge; countdown pill hidden.

### Actions

Hit/Miss buttons are only rendered by the **Livewire** `FlagCard` wrapper, which
`wire:click`s to methods on the parent Livewire page (event bubbling via
`$dispatch('flag-decided', …)`). The anonymous shell knows nothing about
persistence.

---

## 5. Screen template convention (four states)

Every Livewire page renders through this scaffold. This is enforced at Gate 16
review.

```blade
<div>
    @switch($state)
        @case('loading')
            {{-- skeleton with the same layout footprint as success --}}
            @break

        @case('empty')
            {{-- friendly copy + optional CTA. Never a blank page. --}}
            @break

        @case('error')
            {{-- inline error card. Retry button. No red anywhere. --}}
            @break

        @case('success')
        @default
            {{-- the real UI --}}
    @endswitch
</div>
```

`$state` is a public property on the Livewire class, set by mount() and mutation
methods.

---

## 6. Layouts

### `guest.blade.php`
- No bottom nav. Centered content column, max-width 480px on desktop.
- Used for login / signup / paywall entrance / marketing.
- Loads Google Fonts, sets `<html class="dark">`.

### `owner.blade.php`
- Sticky bottom nav (Board icon | FAB `+` | Stats icon).
- FAB opens FlagLog as a modal slide-up (Livewire `wire:navigate` with modal).
- 390px canonical; centers into a fake phone frame at ≥ 768px for founder demo.

### `subscriber.blade.php`
- Pick-card-only layout. No bottom nav (subscribers see one card per day, that's it).
- Renders `PickCard` in the center. Subscription state gated by Livewire
  middleware.

---

## 7. Livewire class summary

| Class | Route | Layout | Owns |
|---|---|---|---|
| `FlagLog` | `/flags/new` | `owner` (modal) | Form submission, optimistic redirect back to ActiveFlags |
| `ActiveFlags` | `/board` | `owner` | Flag list subscription, filter state, pull-to-refresh |
| `PersonalStats` | `/stats` | `owner` | Stats query, range state, count-up refresh trigger |
| `PickCard` | `/pick` | `subscriber` | One-flag-per-day resolver, subscription-gate check |
| `SubscriptionGate` | `/subscribe` | `guest` | Paywall interstitial |
| `FlagCard` (nested) | — | — | Hit/Miss actions, dispatch to parent |
| `FlagForm` (nested) | — | — | Field state, validation, submit |
| `StatsRangeSelector` (nested) | — | — | 30/60/90 toggle, `$dispatch('range-changed', $days)` |

---

## 8. Events (Livewire → Livewire)

| Event | From | To | Payload |
|---|---|---|---|
| `flag-created` | `FlagForm` | `ActiveFlags` (via session flash or `$dispatch('flag-created')`) | `flag: Flag` |
| `flag-decided` | `FlagCard` nested | `ActiveFlags` + `PersonalStats` | `flagId, verdict` |
| `range-changed` | `StatsRangeSelector` | `PersonalStats` | `days: 30|60|90` |
| `filter-changed` | (chip click in `ActiveFlags`) | self | `filter: string` |

---

## 9. Handoff points

- **api-designer** owns the shape of the DTOs passed as `flag` prop and returned
  from stats queries. FlagCard reads from a plain PHP DTO; the mapping from
  Eloquent → DTO is backend-lead's problem.
- **backend-lead** owns the Livewire → repository → Eloquent boundary.
- **product-manager** owns the copy in eyebrows, buttons, empty/error states.
- **qa-lead** verifies the four-state rule at Gate 13.

---

## 10. Open questions for the designer

1. Confirm the `pick-card` variant visual (not shown in the three-screen prototype;
   inferred from the SSOT's paid-tier language).
2. Confirm the `decided` variant treatment (verdict badge style, opacity fade).
3. Confirm skeleton design for `loading` state — the prototype only shows success.
