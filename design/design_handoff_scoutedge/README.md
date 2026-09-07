# Handoff: ScoutEdge — Personal Sports Scouting Log

## Overview

ScoutEdge is a personal sports betting scouting log built around observation, not statistics. The user watches games, flags players they believe are "due" based on what they see, and tracks whether those reads convert over time — proving whether their edge is real.

This handoff covers **three core mobile screens** for v1:

1. **Daily Flag Log** — the 30-second logging form
2. **Active Flags** — the live command-center dashboard
3. **Personal Stats** — the proof-engine analytics page

Target platform: **mobile-first web** (React + Tailwind + Supabase, per the SSOT). Dark mode is the primary and only mode for v1. Designed at iPhone 14/15 dimensions (390 × 844).

---

## About the Design Files

The HTML file in this bundle (`ScoutEdge.dc.html`) is a **design reference**, not production code. It is a single-file prototype showing the intended look, layout, spacing, typography, and interaction affordances of all three screens rendered side-by-side inside iPhone frames on a canvas.

Your job is to **recreate these designs in the target codebase** (React per the SSOT tech stack) using the codebase's established patterns, component library, and state management approach. Do not copy the HTML directly — extract the intent (design tokens, layout structure, component composition) and build it natively.

Also included: `scouting-log-ssot.html` — the founder's full product brief and single source of truth for scope, phases, and business context.

---

## Fidelity

**High-fidelity (hifi).** Every color, size, spacing value, typographic decision, and border-radius in the prototype is intentional. Recreate pixel-perfectly using the tokens in the "Design Tokens" section below. Layout structure (flex/grid, gaps, padding) should match. Component composition and hierarchy should match. Copy text is placeholder-realistic; adjust for real data.

---

## Screens / Views

### 1. Daily Flag Log

**Purpose:** Log a scouting observation in under 30 seconds, one-handed, while watching a game.

**Layout:**
- Full-screen vertical form on `#0A0E1A` background.
- Status bar (16px 32px 8px padding) → Header block (24px 24px 20px) → Form fields (24px horizontal, 22px vertical gap between sections) → Sticky bottom CTA (20px 24px 32px, gradient fade from `#0A0E1A`).

**Header:**
- Eyebrow label "NEW FLAG" — 10px / weight 600 / letter-spacing 0.14em / uppercase / color `#00FF87`.
- Title "File a read." — 26px / weight 600 / letter-spacing -0.02em / line-height 1.1 / color `#F0F4FF`.
- Close button (top right) — 32×32, 8px radius, 1px border `rgba(255,255,255,0.08)`, transparent bg, `#8892A4` icon.
- Timestamp row: `#00FF87` 6px dot + "MON · SEP 6 · 9:41 PM" (11px, `#4D5568`, letter-spacing 0.06em) + "auto" tag (JetBrains Mono, `#8892A4`).

**Form fields (top to bottom):**

1. **Sport toggle** — segmented control, 3 columns, 6px gap, 4px inner padding, `#141928` bg, 10px radius, 1px border `rgba(255,255,255,0.05)`. Active state: `#00FF87` bg + `#05070E` text, weight 600. Inactive: transparent + `#8892A4`. Options: MLB / NBA / NFL.
2. **Player** — text input, 44px left padding (search icon slot), 18px right padding, 16px vertical, `#141928` bg, 12px radius, 1px border `rgba(255,255,255,0.06)`, font size 17px, weight 500, color `#F0F4FF`. Right-aligned metadata tag ("HOU · DH") in JetBrains Mono 10px `#4D5568`.
3. **Observation textarea** — 90px height, same styling as input but no icon slot. Font size 15px, line-height 1.5. Character counter top-right ("62 / 200") in JetBrains Mono `#252D42`.
4. **Confidence** — 3-column grid, 8px gap. Each button: 14px vertical / 8px horizontal padding, 12px radius, dot indicator (6px, colored), tier label (13px weight 600), sub-label (JetBrains Mono 9px). Selected state: `rgba(0,255,135,0.1)` bg + `#00FF87` border + glowing dot (`box-shadow: 0 0 8px #00FF87`). Unselected: `#141928` bg + `rgba(255,255,255,0.06)` border + muted labels.
5. **Conversion window** — 3-column grid, 8px gap. Each button: 14px padding, 12px radius, big number (22px weight 600), "DAY(S)" label (JetBrains Mono 9px, letter-spacing 0.08em). Selected: green-tinted like Confidence.

**Sticky CTA:**
- Full-width button, 18px padding, `#00FF87` bg, `#05070E` text, 14px radius, 15px / weight 700 / letter-spacing 0.06em / uppercase.
- Label "File Flag" + return-key hint (JetBrains Mono 11px, 60% opacity).
- Drop shadow: `0 8px 24px rgba(0,255,135,0.2)`.

**Haptic hints:**
- Light impact when sport / confidence / window is tapped.
- Success (medium) on File Flag submit.

---

### 2. Active Flags

**Purpose:** Command-center dashboard of every live flag. Urgent items surface at the top.

**Layout:**
- Status bar → Header (with urgent counter) → Filter chips (horizontal scroll) → "Today's Attention" section with 2 urgent cards → "In Window" section with regular cards → Sticky bottom nav.

**Header:**
- Left: eyebrow "ACTIVE BOARD" + title "12 flags open." (same type spec as Screen 1).
- Right: urgent counter "03" (JetBrains Mono 20px, `#FFB547`) + "VERDICT DUE" label (9px, `#FFB547`, letter-spacing 0.14em).

**Filter chips (horizontally scrollable row):**
- Padding 6px 12px, 999px radius, 12px font, weight 500 / 600.
- Active: `#F0F4FF` bg + `#05070E` text.
- Inactive: transparent + `#8892A4` + 1px border `rgba(255,255,255,0.08)`.
- Options: All · 12, MLB · 8, NBA · 4, High · 5.

**Section headers:**
- "TODAY'S ATTENTION" — 10px / 600 / 0.14em / uppercase / `#FFB547` + pulsing 6px amber dot + divider line `rgba(255,181,71,0.15)`.
- "IN WINDOW" — same spec but `#4D5568` + `rgba(255,255,255,0.05)` divider.

**Urgent card (featured):**
- Background: `linear-gradient(180deg, #1E1810 0%, #141928 100%)`.
- 1px border `rgba(255,181,71,0.25)`, 14px radius, 16px padding.
- 3px left accent stripe `#FFB547` (absolute-positioned).
- Header row: player name (17px weight 600) + team tag (JetBrains Mono 10px `#6B7A99`) + confidence dot + sport/prop label; right side big "0d" (JetBrains Mono 22px `#FFB547`) + "CLOSES TONIGHT" label.
- Observation text (13px, `#B8C0D0`, line-height 1.5).
- Two action buttons in 2-column grid, 8px gap:
  - **Hit:** `rgba(0,255,135,0.1)` bg, `#00FF87` text, `rgba(0,255,135,0.3)` border, 10px radius, 11px padding, 12px weight 700 uppercase.
  - **Miss:** `rgba(255,92,92,0.05)` bg, `#FF5C5C` text, `rgba(255,92,92,0.25)` border, same shape.

**Secondary urgent card (compact):**
- Same background as regular card but with faded amber left stripe.
- Single row: player + team + truncated observation + right-side day counter.

**Regular flag card:**
- `#141928` bg, 12px radius, 14px 16px padding, 1px border `rgba(255,255,255,0.05)`.
- Row layout: confidence dot + player name (15px weight 600) + team tag; observation (12px, ellipsis truncate); right-side "2d LEFT" counter.

**Bottom nav (sticky):**
- `rgba(10,14,26,0.85)` bg + `backdrop-filter: blur(20px)`, 1px top border.
- 12px 32px 28px padding, `justify-content: space-around`.
- Two icon nav items (Board, Stats — 22×22 icons, 9px labels letter-spacing 0.06em) flanking a **primary FAB**: 48×48, 14px radius, `#00FF87` bg, `#05070E` "+" glyph (24px), shadow `0 8px 20px rgba(0,255,135,0.3)`.

**Haptic hints:**
- Medium impact on Hit tap; heavy impact on Miss tap.
- Selection tick on filter chip change.

---

### 3. Personal Stats

**Purpose:** The proof engine. Numbers-first Bloomberg-style layout showing whether the edge is real.

**Layout:**
- Status bar → Header (with 30/60/90-day segmented control) → Headline card → Trend sparkline → By Confidence table → 2-column split (By Sport / By Window) → Streak strip → Bottom padding.

**Header:**
- Left: eyebrow "PERFORMANCE" + title "The record."
- Right: 3-option segmented control (30d / 60d / 90d): 3px inner padding, `#141928` bg, 8px radius. Active: `#1E2538` bg + `#F0F4FF`. Inactive: transparent + `#4D5568`. 11px weight 600.

**Headline hit-rate card:**
- `#141928` bg, 16px radius, 24px padding, 1px border `rgba(255,255,255,0.05)`.
- Ambient glow: 120×120 radial gradient `rgba(0,255,135,0.08)` top-right corner.
- Row 1: "HIT RATE · 60d" eyebrow + delta pill (`rgba(0,255,135,0.1)` bg, tiny up-triangle, "+3.2" in JetBrains Mono 10px `#00FF87`).
- **Big number: `27.4` in JetBrains Mono 64px weight 600, `#00FF87`, letter-spacing -0.04em, line-height 1.** Followed by `%` at 22px weight 500 in 50%-opacity green.
- Divider row: three stats (Logged 73 / Decided 58 / Pending 15) — JetBrains Mono 15px weight 600 numbers with 10px uppercase 0.08em labels below. Pending number colored `#FFB547`.

**Trend sparkline:**
- `#141928` bg, 12px radius, 18px 20px padding.
- Header: "TREND" eyebrow + "7-day rolling" (JetBrains Mono 10px `#6B7A99`).
- SVG viewbox 320×70, line stroke `#00FF87` at 1.5px, area fill using a top-to-bottom gradient `#00FF87` 0.3 → 0 alpha. Baseline dashed at y=35 (`#252D42` stroke-dasharray 2,3). End marker: 3px filled circle + 6px stroke ring, both `#00FF87`.
- X-axis labels JetBrains Mono 9px `#4D5568`.

**By Confidence table:**
- `#141928` bg, 12px radius, 1px border, `overflow: hidden`.
- Three rows separated by 1px `rgba(255,255,255,0.05)` dividers.
- Row grid: `90px 1fr 60px`, 12px gap, 14px 18px padding.
- Left: dot + label (12px weight 500).
- Middle: 4px-tall progress bar in `#1E2538` with tier-colored fill (`#00FF87` / `#FFB547` / `#6B7A99`).
- Right: percentage in JetBrains Mono 14px weight 600 (colored green for High, white otherwise).

**Split grid (By Sport / By Window):**
- 2-column grid, 10px gap.
- Each cell: `#141928` bg, 12px radius, 14px padding.
- Eyebrow + 3 rows of `label / value` (11px label `#8892A4`, JetBrains Mono 13px weight 600 value).
- Empty state uses "—" in `#4D5568`.

**Streak strip:**
- `rgba(0,255,135,0.04)` bg, 12px radius, 1px border `rgba(0,255,135,0.15)`, 16px 20px padding.
- Left: eyebrow "CURRENT STREAK" (`#00FF87`) + description "4 hits in a row · MLB" (13px `#B8C0D0`).
- Right: 5 vertical bars (10×22 each, 4px gap, 2px radius). Filled bars `#00FF87`; empty bars `#252D42`.

---

## Interactions & Behavior

**Global:**
- All primary tap targets ≥ 44×44 pt.
- Dark mode only.
- Font stack: Space Grotesk (300–700) for UI + JetBrains Mono (400–600) for all numeric data.

**Screen 1 — Daily Flag Log:**
- Sport / Confidence / Window buttons: single-select radio behavior with immediate visual state change.
- Player input: autocomplete against a player search API (or plain text fallback for v1 per SSOT).
- Character counter live-updates on textarea input; turns amber at 90% and red at 100%.
- File Flag: disabled until player + sport + confidence + window are set. Submits and pops the modal / navigates back to Active Flags with the new card animating in at the top.
- Haptics: `.selection` on radio taps; `.success` on submit.

**Screen 2 — Active Flags:**
- Filter chips: single-select; changing filter re-orders/re-filters cards with a 200ms crossfade.
- Urgent cards (0 days remaining) are always pinned above regular cards regardless of filter.
- Hit/Miss buttons: tap confirms via haptic (medium/heavy), card animates out (200ms slide-right + fade), stats update.
- Card tap (anywhere outside Hit/Miss): opens Flag Detail view (out of scope for this handoff).
- FAB tap: opens Daily Flag Log as a modal from the bottom.
- Pull-to-refresh at top of list.
- Countdown "Xd" recomputes at midnight local; `0d` triggers amber-pulse animation on its dot (`animation: pulse-dot 1.6s ease-in-out infinite`).

**Screen 3 — Personal Stats:**
- Time-range segmented control (30/60/90) refetches and animates all numbers with a 400ms count-up (JetBrains Mono numerals). Delta pill (+3.2) recomputes vs. previous window.
- Sparkline: last data point has a subtle pulsing ring (2s loop, opacity 0.3 → 0).
- Progress bars in "By Confidence" animate width from 0 on mount (500ms `cubic-bezier(0.2, 0.8, 0.2, 1)`).
- Empty / early-data states: when < 10 flags decided, show muted placeholder copy ("Data building — 5 of 10 flags decided") in place of the sparkline and delta pill.

---

## State Management

Recommended state shape (per SSOT tech stack: React + Supabase):

```ts
type Sport = 'MLB' | 'NBA' | 'NFL';
type Confidence = 'high' | 'medium' | 'watch';
type Window = 1 | 2 | 3;
type Status = 'active' | 'hit' | 'miss' | 'expired';

interface Flag {
  id: string;
  userId: string;
  createdAt: string;       // ISO
  expiresAt: string;       // createdAt + window days
  decidedAt: string | null;
  sport: Sport;
  playerName: string;
  team: string | null;
  position: string | null;
  observation: string;     // ≤ 200 chars
  confidence: Confidence;
  window: Window;
  status: Status;
}

interface Stats {
  range: 30 | 60 | 90;
  overall: { hitRate: number; delta: number; logged: number; decided: number; pending: number };
  bySport: Record<Sport, number | null>;
  byConfidence: Record<Confidence, number>;
  byWindow: Record<1 | 2 | 3, number>;
  trend: Array<{ date: string; rollingHitRate: number }>;
  streak: { type: 'hit' | 'miss'; count: number; sport: Sport };
}
```

**Key transitions:**
- `active → hit | miss` — user taps verdict button. Persist decidedAt = now.
- `active → expired` — server cron or client-side check when `now > expiresAt` without decision.
- New flag submit: optimistic insert at top of Active list, then reconcile with Supabase response.

**Data fetching:**
- Active Flags: subscribe to `flags where userId = me and status in ('active','expired')`, order by `expiresAt asc`.
- Stats: compute server-side (Supabase RPC) filtered by range; re-run on range change.

---

## Design Tokens

### Colors

| Token | Hex | Use |
|---|---|---|
| `--navy` | `#0A0E1A` | Primary app background |
| `--canvas` | `#05070E` | Canvas / outer background |
| `--slate` | `#141928` | Card / input background |
| `--slate-mid` | `#1E2538` | Elevated / active segmented |
| `--slate-edge` | `#252D42` | Chip background / bar track |
| `--green` | `#00FF87` | Primary accent / Hit / High confidence |
| `--green-dim` | `#00C869` | Secondary green |
| `--green-glow` | `rgba(0,255,135,0.12)` | Green tint fill |
| `--amber` | `#FFB547` | Pending / Medium confidence / urgent countdown |
| `--red` | `#FF5C5C` | Miss verdict only |
| `--watch` | `#6B7A99` | Watch tier |
| `--text` | `#F0F4FF` | Primary text |
| `--text-strong` | `#B8C0D0` | Body copy on cards |
| `--text-mid` | `#8892A4` | Secondary text |
| `--text-dim` | `#4D5568` | Tertiary / eyebrows |
| `--border` | `rgba(255,255,255,0.05)` | Standard hairline |
| `--border-soft` | `rgba(255,255,255,0.06–0.08)` | Input / chip borders |

### Typography

- **Family:** Space Grotesk (UI) / JetBrains Mono (all numeric data, timestamps, tags).
- **Screen title:** 26px / 600 / -0.02em / line-height 1.1.
- **Card title (player name):** 15–17px / 600 / -0.01em.
- **Eyebrow / section label:** 10px / 600 / 0.14em / uppercase.
- **Body:** 13–15px / 400–500 / line-height 1.5.
- **Metadata tag:** 10–11px / JetBrains Mono / 0.06em.
- **Big stat number:** 64px / JetBrains Mono / 600 / -0.04em / line-height 1.
- **Medium stat number:** 22px / 600 / -0.02em.

### Spacing scale

Use multiples of 4: `4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24, 28, 32, 48`.

### Border radius

- Chip / pill: `999px`
- Small (button, input inner): `7–8px`
- Medium (input, card small): `10–12px`
- Large (card): `12–14px`
- Feature card: `16px`
- Phone frame: `38px inner / 48px outer`

### Shadows

- Primary CTA: `0 8px 24px rgba(0,255,135,0.2)`
- FAB: `0 8px 20px rgba(0,255,135,0.3)`
- Phone frame drop: `0 40px 80px -20px rgba(0,0,0,0.6)` (canvas only, not in-app)
- Confidence dot glow (selected High): `0 0 8px #00FF87`

### Animations

- `pulse-dot`: opacity 1 → 0.35 → 1, 1.6s ease-in-out infinite.
- Progress bar reveal: width 0 → target, 500ms cubic-bezier(0.2, 0.8, 0.2, 1).
- Number count-up: 400ms ease-out.
- Card exit (Hit/Miss): 200ms slide-right + fade.

---

## Assets

- **Fonts:** Google Fonts — `Space Grotesk` (300, 400, 500, 600, 700) and `JetBrains Mono` (400, 500, 600).
- **Icons:** All icons in the prototype are inline SVG (search, battery/signal, nav, delta triangle). Replace with the codebase's icon library (Lucide, Heroicons, SF Symbols equivalents) at matching sizes.
- **No image assets** — the design is entirely typographic + data-driven.
- **Team logos:** not shown in v1 (per SSOT, keep it minimal); the "HOU · DH" metadata slot is text-only.

---

## Files in this bundle

- `ScoutEdge.dc.html` — the high-fidelity design reference showing all three screens side-by-side inside iPhone frames.
- `scouting-log-ssot.html` — the founder's single-source-of-truth product brief (concept, screens, tech stack, monetization, risks, phases). Read this for full product context and business logic.
- `README.md` — this document.

---

## Notes for the implementer

- **Speed of logging is the #1 UX property.** Every extra tap in the Daily Flag Log is a flag that doesn't get logged. Count the taps in your implementation and make sure defaults / autofocus / return-key submit all work.
- **Confidence colors are a system, not decoration.** Green / Amber / Watch-slate must be identical across all three screens. Never introduce a fourth color for a tier.
- **Red is reserved for Miss verdicts only.** Do not use it for errors, destructive actions, or urgency (urgency uses amber).
- **The Personal Stats page is the sales tool** — it eventually becomes what paying subscribers see. Numbers first, decoration last. Bloomberg-terminal restraint.
- **Dark mode is primary and only for v1.** Do not design or ship a light mode until validated.
- **Framework:** Per SSOT — React + Tailwind + Supabase, deployed on Vercel. If a codebase already exists, follow its conventions; if not, this is the recommended stack.
