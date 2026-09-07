# ScoutEdge — `/design-system` Showcase Route (Implementation Plan)

**Owner:** Chloe (frontend-lead) — plan only.
**Implementer:** Yuki (frontend-developer), later — after the Laravel scaffold + tokens
land. Do NOT implement yet.
**Purpose:** Give the founder a single URL to open and visually verify that every token
and component in the design system rendered correctly, *before* we build a single
real screen. If the showcase looks right, the tokens are right; if it looks wrong,
we fix the config, not the pages.

---

## 1. Route + access

- Route: `GET /design-system`.
- Middleware: `env('APP_ENV') !== 'production'` (dev + staging only). Never served
  in production.
- Layout: `owner.blade.php` (so the bottom nav / fonts / dark shell all light up).
- Livewire page: `App\Livewire\ScoutEdge\DesignSystemShowcase` — read-only, no data
  fetching, static demo data hardcoded.

---

## 2. Page structure

Single scrollable page. Sections in order:

### 2.1 Color swatches
- One card per token from DESIGN-SYSTEM.md §2.
- Each swatch: 80×80 filled square with a 1px hairline border, hex value below in
  `font-mono text-mono-xs text-text-dim`, token name above in
  `text-eyebrow text-text-mid`.
- Group by role: **Backgrounds** (canvas → slate-edge), **Accents** (green,
  green-dim, green-glow, amber, red, watch), **Text** (text → text-dim), **Borders**
  (border, border-soft), **Semantic aliases** (tier-high, tier-medium, tier-watch,
  verdict-hit, verdict-miss).
- Semantic aliases render as small pills next to the source color to prove they
  resolve to the same value.

### 2.2 Typography specimens
Two subsections: **Space Grotesk (UI)** and **JetBrains Mono (numeric)**.

Each specimen row:
- Left: class name in `font-mono text-mono-xs text-text-dim` (e.g. `text-title`).
- Middle: the actual text at the target size, using the target family/weight/tracking.
- Right: the resolved size in `font-mono text-mono-xs text-text-dim` (e.g. `26px`).

Order matches the tables in DESIGN-SYSTEM §3. Sample strings:
- UI: "File a read." (title), "Alex Bregman" (card-lg/card), "Called ropes off the
  Green Monster in warmups" (body), "MLB · 8" (meta/micro), "NEW FLAG" (eyebrow),
  "DAY(S)" (nano).
- Mono: `27.4` (hero), `0d` (2xl), `03` (xl), `73` (lg), `47%` (md), `HOU · DH`
  (base/sm/xs), `SEP 6` (nano).

### 2.3 Tier examples
- Three rows, one per tier (High / Medium / Watch).
- Each row: dot at 6px, dot at 12px, dot at 6px with `selected` (glow only for
  High), tier label ("HIGH"), tier hex.
- Underneath: the confidence-grid tile as it appears in FlagLog (selected +
  unselected side by side).

### 2.4 FlagCard variants
One card per variant × verdict combination, labeled with variant name in an
eyebrow above.

| Row | Variant | Verdict | showActions |
|---|---|---|---|
| 1 | `urgent` | null | true |
| 2 | `urgent` | hit | false |
| 3 | `urgent` | miss | false |
| 4 | `urgent-secondary` | null | false |
| 5 | `in-window` | null | false |
| 6 | `decided` | hit | false |
| 7 | `decided` | miss | false |
| 8 | `decided` | expired | false |
| 9 | `pick-card` | null | false |

All using the same hardcoded fake flag (`Alex Bregman`, MLB, HOU · DH, "Called
ropes off the Green Monster in warmups", high confidence, window 1). Vary only
what the variant/verdict changes.

### 2.5 Button states
- **Primary CTA** (`<x-scoutedge.button-cta>File Flag</x-scoutedge.button-cta>`): default, hover, pressed, disabled.
- **FAB** (`variant=fab`): default, hover.
- **Hit button** (from FlagCard urgent): default.
- **Miss button** (from FlagCard urgent): default.
- **Filter chip**: active, inactive.
- **Sport toggle**: active MLB / inactive MLB.
- **Segmented range (30d/60d/90d)**: rendered whole with 60d active.

### 2.6 Sparkline sample
- Full 320×70 sparkline with a hardcoded 30-point array showing a mild upward
  trend.
- End marker with pulsing ring (proves the `animate-pulse-ring` keyframe works).
- Below: dashed baseline is visible, x-axis labels present.

### 2.7 Progress bars
- Three bars stacked: green (75%), amber (48%), watch (22%).
- Rendered inside a container that mounts after a `setTimeout(50)` so the width
  transition from 0 → target is visible (proves the 500ms cubic-bezier reveal
  works).

### 2.8 Animations rig
- Pulse-dot: amber 6px dot pulsing.
- Pulse-ring: green ring pulsing.
- Count-up: a button that increments a `font-mono text-mono-hero` number from
  0.0 → 27.4 with `animate-count-up`, once per click.
- Card-exit: a mini card with a button that plays the 200ms slide-right + fade
  on click, then resets after 400ms.

### 2.9 Layout primitives
- Streak strip at 4/5 filled.
- Delta pill at `+3.2` and `-1.4`.
- Eyebrow variants: dim, green, amber.
- Section dividers: amber-pulse, dim-static.
- Metric tile: `73 LOGGED`, `58 DECIDED`, `15 PENDING` (last one in amber).
- Phone status bar.

### 2.10 Spacing + radius reference (compact)
- Radius: swatch grid showing r7, r8, r10, r12, r14, rounded-2xl, r38, r48,
  rounded-full — each a 60×60 filled slate card with the class name labeled below.
- Spacing: horizontal ruler with tick marks at 4, 6, 8, 10, 12, 14, 16, 18, 20,
  22, 24, 28, 32, 48 — helps eyeball the extended `4.5`, `5.5`, `22.5` entries.

### 2.11 Shadow reference
- Four cards in a row, each showing one shadow (`shadow-cta`, `shadow-fab`,
  `shadow-glow-high`, `shadow-phone-frame`) with the class name labeled beneath.

---

## 3. Acceptance criteria for the showcase page

At Gate 16 (frontend PR review) the showcase must:

- [ ] Load at `/design-system` in dev without console errors.
- [ ] Every hex in section 2.1 matches DESIGN-SYSTEM §2 exactly.
- [ ] Every font-size in section 2.2 renders at the exact px the label declares
      (verified with browser inspector).
- [ ] Every FlagCard variant in section 2.4 renders visually identical to the
      corresponding element in `ScoutEdge.dc.html`.
- [ ] Every animation in section 2.8 plays correctly and respects
      `prefers-reduced-motion` (either pauses or reduces to a fade).
- [ ] Zero real data: nothing routes to a controller, nothing hits the DB.
- [ ] Zero use of `text-[…]` / `bg-[#…]` arbitrary Tailwind values. Every class
      resolves through the config.
- [ ] Route is blocked in production.

---

## 4. Why this page exists

Building three product screens on top of a wrong token = three PRs to redo. Building
one showcase page first and comparing swatch-by-swatch to the designer's spec catches
the mistake at token-config time. It is also the founder's checkpoint: if the founder
opens `/design-system` and it looks like the mockup, we ship product screens with
confidence; if not, we fix the config, not the pages.
