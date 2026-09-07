# ScoutEdge — Frontend Design System

**Owner:** Chloe (frontend-lead)
**Source of truth:** `design/design_handoff_scoutedge/README.md` + `ScoutEdge.dc.html`
**Status:** Extracted for implementation. Locked for v1.

This document is the frontend contract. It translates the designer's handoff into the
tokens and conventions Blade / Livewire / Tailwind will use. No token below is invented —
every value is taken from the handoff's Design Tokens section or from an explicit measure
in the three-screen prototype.

---

## 1. Philosophy

- **Dark mode only for v1.** No `light:` variants, no theme toggle, no OS-preference
  fallback. The `<html>` element ships with `class="dark"` hardcoded so that the moment
  we ever add a light theme, existing components will continue to render dark and we can
  introduce `light:` variants incrementally without a rewrite.
- **Mobile-first.** Primary breakpoint is 390px (iPhone 14/15). Secondary breakpoints:
  768px (tablet), 1280px (desktop-optional). We design for one thumb first, then relax.
- **Numbers-first typography.** Every number, timestamp, tag, and code-like token uses
  JetBrains Mono. Every human-readable label uses Space Grotesk. This is a Bloomberg-
  terminal design language and mixing families is deliberate — do not "normalize" a
  mono number back to sans.
- **Confidence colors are a system.** Green (High), Amber (Medium), Watch-slate (Watch).
  Identical across every screen. No fourth tier, no shade swap.
- **Red is reserved for Miss verdicts only.** Never errors, destructive actions, or
  urgency. Urgency uses amber.

---

## 2. Color tokens

Every color is defined in `tailwind.config.js` as a theme extension. Use the Tailwind
class (`bg-slate`, `text-green`, `border-border-soft`) — never inline hex.

| Token | Hex / rgba | Use |
|---|---|---|
| `canvas` | `#05070E` | Outer canvas background (outside app frame) |
| `navy` | `#0A0E1A` | Primary in-app background |
| `slate` | `#141928` | Card and input background |
| `slate-mid` | `#1E2538` | Elevated surface / active segmented item |
| `slate-edge` | `#252D42` | Chip / progress-bar track / empty streak bar |
| `green` | `#00FF87` | Primary accent · Hit · High confidence |
| `green-dim` | `#00C869` | Secondary green (hover/press) |
| `green-glow` | `rgba(0,255,135,0.12)` | Green tint fill (selected chip bg, streak bg) |
| `amber` | `#FFB547` | Pending · Medium confidence · Urgent countdown |
| `red` | `#FF5C5C` | Miss verdict only |
| `watch` | `#6B7A99` | Watch tier confidence + team-tag secondary |
| `text` | `#F0F4FF` | Primary text |
| `text-strong` | `#B8C0D0` | Body copy on cards |
| `text-mid` | `#8892A4` | Secondary text |
| `text-dim` | `#4D5568` | Tertiary / eyebrow labels |
| `border` | `rgba(255,255,255,0.05)` | Standard hairline |
| `border-soft` | `rgba(255,255,255,0.08)` | Input, chip, close-button border |

Semantic aliases (implemented as additional keys pointing at the same values):

| Alias | Points to | Rationale |
|---|---|---|
| `tier-high` | `green` | Tier system readability at call site |
| `tier-medium` | `amber` | " |
| `tier-watch` | `watch` | " |
| `verdict-hit` | `green` | Buttons and card exit-state |
| `verdict-miss` | `red` | " |

Tint fills (used inline via arbitrary values, but documented for consistency):
- Hit button bg: `rgba(0,255,135,0.1)` · border `rgba(0,255,135,0.3)`
- Miss button bg: `rgba(255,92,92,0.05)` · border `rgba(255,92,92,0.25)`
- Urgent card border: `rgba(255,181,71,0.25)`
- Urgent section divider: `rgba(255,181,71,0.15)`
- Streak strip: bg `rgba(0,255,135,0.04)` · border `rgba(0,255,135,0.15)`

---

## 3. Typography

**Families** (loaded via `<link>` in the guest/owner layouts):
- Space Grotesk 300, 400, 500, 600, 700 → `font-sans`
- JetBrains Mono 400, 500, 600 → `font-mono`

**Scale (Space Grotesk / UI):**

| Class | Size | Weight | Tracking | Use |
|---|---|---|---|---|
| `text-title` | 26px | 600 | -0.02em | Screen title ("File a read.", "12 flags open.", "The record.") |
| `text-card-lg` | 17px | 600 | -0.01em | Player name in urgent card + input font |
| `text-card` | 15px | 600 | -0.01em | Player name in regular card, CTA label, streak description |
| `text-body` | 13px | 400–500 | 0 | Observation body copy, tier label |
| `text-meta` | 12px | 500–700 | 0 | Filter chip label, regular-card observation, Hit/Miss button |
| `text-micro` | 11px | 500–600 | 0.06em | Timestamp, segmented control (30d/60d/90d), Hit/Miss button hint |
| `text-eyebrow` | 10px | 600 | 0.14em | Section labels ("NEW FLAG", "ACTIVE BOARD", "PERFORMANCE"), uppercase |
| `text-nano` | 9px | 600 | 0.06–0.08em | Sub-labels ("DAY(S)"), nav labels, x-axis labels |

**Scale (JetBrains Mono / numeric):**

| Class | Size | Weight | Tracking | Use |
|---|---|---|---|---|
| `font-mono text-mono-hero` | 64px | 600 | -0.04em | Big hit-rate number (`27.4`) |
| `font-mono text-mono-2xl` | 22px | 600 | -0.02em | Window "1"/"2"/"3", urgent card "0d" counter |
| `font-mono text-mono-xl` | 20px | 600 | 0 | Urgent counter in header ("03") |
| `font-mono text-mono-lg` | 15px | 600 | 0 | Divider stats (Logged/Decided/Pending numbers) |
| `font-mono text-mono-md` | 14px | 600 | 0 | Progress-bar percentage |
| `font-mono text-mono-base` | 13px | 600 | 0 | Split-grid values |
| `font-mono text-mono-sm` | 11px | 400 | 0 | Timestamp, "auto" tag, CTA return-key hint |
| `font-mono text-mono-xs` | 10px | 400–500 | 0 | Team tag ("HOU · DH"), delta pill, character counter |
| `font-mono text-mono-nano` | 9px | 400 | 0 | Sub-labels ("DAY(S)"), x-axis labels |

Line-heights:
- `leading-tight` (1.1) — screen titles, hero numbers
- `leading-normal` (1.5) — body copy, observation text
- Everything else — Tailwind default

---

## 4. Spacing

We use Tailwind's 4-based scale directly. The design uses these values: `4, 6, 8, 10,
12, 14, 16, 18, 20, 22, 24, 28, 32, 48`. Tailwind's default gives most of these
(`p-1`=4, `p-1.5`=6, `p-2`=8, `p-2.5`=10, `p-3`=12, `p-3.5`=14, `p-4`=16, `p-5`=20,
`p-6`=24, `p-7`=28, `p-8`=32, `p-12`=48). We extend for the gaps:

| Class | Value | Use |
|---|---|---|
| `p-4.5` / `gap-4.5` | 18px | Sparkline card padding, several form field paddings |
| `p-5.5` / `gap-5.5` | 22px | Form field vertical gap |
| `h-22.5` | 90px | Observation textarea height |

Convention: prefer named scale classes over arbitrary values. Only reach for
`p-[22px]` when the value is a genuine one-off.

---

## 5. Border radius

| Class | Value | Use |
|---|---|---|
| `rounded-r7` | 7px | Small button inner |
| `rounded-r8` | 8px | Close button, segmented control outer |
| `rounded-r10` | 10px | Sport toggle outer, Hit/Miss button |
| `rounded-r12` | 12px | Input, medium card, filter chip container, regular flag card, split cell, sparkline card, streak strip |
| `rounded-r14` | 14px | Urgent flag card, primary CTA, FAB |
| `rounded-2xl` | 16px | Headline hit-rate card (feature card) |
| `rounded-r38` | 38px | Phone-frame inner (design canvas only) |
| `rounded-r48` | 48px | Phone-frame outer (design canvas only) |
| `rounded-full` | 9999px | Filter chip pill, tier dot, sparkline end marker |

---

## 6. Shadows

| Class | Value | Use |
|---|---|---|
| `shadow-cta` | `0 8px 24px rgba(0,255,135,0.2)` | Primary CTA ("File Flag") |
| `shadow-fab` | `0 8px 20px rgba(0,255,135,0.3)` | FAB "+" button |
| `shadow-glow-high` | `0 0 8px #00FF87` | Selected High-tier confidence dot |
| `shadow-phone-frame` | `0 40px 80px -20px rgba(0,0,0,0.6)` | Canvas-only, not in-app |

---

## 7. Animations

Four signature motions. All defined as `@keyframes` and exposed via Tailwind
`animate-*` classes.

| Class | Keyframe | Duration / easing | Use |
|---|---|---|---|
| `animate-pulse-dot` | `pulse-dot` | 1.6s ease-in-out infinite | Amber dot on "TODAY'S ATTENTION" section header + any `0d` countdown |
| `animate-pulse-ring` | `pulse-ring` | 2s ease-in-out infinite | Sparkline last-point pulsing ring (opacity 0.3 → 0) |
| `animate-count-up` | `count-up` | 400ms ease-out | Stats numbers on range change (JS-driven counter with fade-in fallback) |
| Progress bar reveal | inline transition | 500ms cubic-bezier(0.2, 0.8, 0.2, 1) | Width 0 → target on `By Confidence` bar mount |
| Card exit | inline transition | 200ms ease-out | 200ms slide-right + fade on Hit/Miss verdict |

Number count-up is a JS behaviour (Alpine `x-data` or Livewire hook); the CSS
animation exists as a fallback micro-fade so screen readers and no-JS clients still
see the correct final number.

---

## 8. Class conventions (Blade + Tailwind)

- **Use tokens, never hex.** `bg-slate`, not `bg-[#141928]`. If a shade you need does
  not exist as a token, propose it here first — do not extend `tailwind.config.js`
  ad-hoc.
- **Prefer Blade components over utility soup.** If the same combination of ≥6
  classes appears in two places, extract an anonymous component
  (`<x-scoutedge.eyebrow>`, `<x-scoutedge.tier-dot>`).
- **Numeric spans use `.font-mono`.** Every number in JSX-like Blade markup:
  `<span class="font-mono text-mono-xs text-watch">HOU · DH</span>`.
- **State via `wire:` + Tailwind, never inline `style="display:none"`.** Use
  `@class(['...' => $condition])`.
- **Tap targets ≥ 44×44.** If a control is smaller visually, wrap it in a padded
  hit area.
- **Don't use `dark:` variants** in v1. They add noise. When we add light later,
  we'll audit component by component and add the `light:` prefix instead.

---

## 9. Accessibility floor (WCAG 2.1 AA)

- All primary tap targets ≥ 44×44 pt (SSOT §7 alignment).
- Focus visible on every interactive element — use `focus-visible:ring-2
  focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy`.
- Confidence tier is never conveyed by color alone; the tier label ("HIGH",
  "MEDIUM", "WATCH") always accompanies the dot for screen readers even when
  visually hidden on compact cards (`sr-only`).
- Countdown "0d" pulse is decorative motion — respect `prefers-reduced-motion` by
  pausing the animation.
- Character counter's color change (amber at 90%, red at 100%) is paired with an
  `aria-live="polite"` announcement.
- All numbers rendered with `font-mono` include a hidden `<span class="sr-only">`
  when their meaning is not obvious from context (e.g. "2d LEFT" → `sr-only`
  "2 days left").

---

## 10. Guidance for future Blade components

Before you build a component:

1. **Read this doc, top to bottom.** Every design decision has one right answer.
2. **Reuse from `resources/views/components/scoutedge/`** first. FlagCard is the
   biggest one — do not fork it.
3. **If a new token is needed, propose it in a PR to this doc.** Do not extend
   `tailwind.config.js` without updating this file in the same commit.
4. **Every screen has four states: loading / empty / error / success.** Sketch
   the four states in a comment at the top of your Livewire component before
   writing the render logic.
5. **Numbers are mono, labels are sans.** Repeat until reflex.
6. **When the design references pixel values not in this doc, stop and ask the
   designer** — do not guess. Ambiguities are logged in Section 11.

---

## 11. Interpretive notes / resolved ambiguities

- The designer's README says "React + Tailwind + Supabase" as the target stack, but
  the founder locked Laravel 12 + Livewire + Blade + Tailwind for the project. The
  design tokens are stack-neutral; state shape in the handoff's TS interface is a
  useful blueprint but we will model it in Eloquent (data-architect owns).
- The README lists border-radius as ranges ("7–8px", "10–12px", "12–14px"). I took
  both endpoints as distinct tokens (`r7`/`r8`, `r10`/`r12`, `r12`/`r14`) because
  the prototype uses each end at different call sites.
- The urgent counter in the Active Flags header is 20px (screen 2 spec) but the
  urgent card "0d" is 22px (screen 2 spec). Both mono, both amber. Kept as two
  scale entries (`text-mono-xl` = 20, `text-mono-2xl` = 22) rather than collapsing.
- `border-soft` is documented in the tokens table as "0.06–0.08". Locked at `0.08`
  as the single token; the few 0.06 call sites can use an arbitrary value.
- No token supplied for the character counter's amber/red at 90%/100%. Reused
  `amber` and `red` per the "red only for Miss" rule — this is a warning state
  about content length, semantically closest to urgency, so amber is correct and
  red at 100% is a hard-cap indicator that maps to "your text is now being
  truncated / rejected" (verdict-like finality). Flagged for designer review.
