/** @type {import('tailwindcss').Config} */
// ScoutEdge — Tailwind configuration (draft)
// Owner: frontend-lead (Chloe). Source: docs/frontend/DESIGN-SYSTEM.md
// Drop into the Laravel app root as tailwind.config.js when the scaffold exists.
// Do NOT add tokens ad-hoc; propose in DESIGN-SYSTEM.md first.

module.exports = {
  // Dark mode is the ONLY mode for v1. We still set darkMode: 'class' and
  // hardcode <html class="dark"> so that any future light theme can be added
  // by introducing `light:` variants without a rewrite of existing markup.
  darkMode: 'class',

  content: [
    './resources/**/*.blade.php',
    './resources/**/*.js',
    './app/**/*.php',
  ],

  theme: {
    extend: {
      colors: {
        // Backgrounds
        canvas:       '#05070E',
        navy:         '#0A0E1A',
        slate:        '#141928',
        'slate-mid':  '#1E2538',
        'slate-edge': '#252D42',

        // Accents / system
        green:        '#00FF87',
        'green-dim':  '#00C869',
        'green-glow': 'rgba(0,255,135,0.12)',
        amber:        '#FFB547',
        red:          '#FF5C5C',
        watch:        '#6B7A99',

        // Text
        text:         '#F0F4FF',
        'text-strong':'#B8C0D0',
        'text-mid':   '#8892A4',
        'text-dim':   '#4D5568',

        // Borders (rgba tokens usable via border-border / border-border-soft)
        border:       'rgba(255,255,255,0.05)',
        'border-soft':'rgba(255,255,255,0.08)',

        // Semantic aliases (map to the tier + verdict system).
        'tier-high':    '#00FF87',
        'tier-medium':  '#FFB547',
        'tier-watch':   '#6B7A99',
        'verdict-hit':  '#00FF87',
        'verdict-miss': '#FF5C5C',
      },

      fontFamily: {
        sans: ['"Space Grotesk"', 'system-ui', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'ui-monospace', 'monospace'],
      },

      // Exact px sizes used in the three-screen prototype. Second entry in each
      // tuple is Tailwind's line-height / letter-spacing config.
      fontSize: {
        // UI (Space Grotesk)
        'title':     ['26px', { lineHeight: '1.1',  letterSpacing: '-0.02em', fontWeight: '600' }],
        'card-lg':   ['17px', { lineHeight: '1.3',  letterSpacing: '-0.01em', fontWeight: '600' }],
        'card':      ['15px', { lineHeight: '1.3',  letterSpacing: '-0.01em', fontWeight: '600' }],
        'body':      ['13px', { lineHeight: '1.5' }],
        'meta':      ['12px', { lineHeight: '1.4' }],
        'micro':     ['11px', { lineHeight: '1.3',  letterSpacing: '0.06em' }],
        'eyebrow':   ['10px', { lineHeight: '1.2',  letterSpacing: '0.14em', fontWeight: '600' }],
        'nano':      ['9px',  { lineHeight: '1.2',  letterSpacing: '0.08em', fontWeight: '600' }],

        // Numeric (JetBrains Mono) — paired with `.font-mono`
        'mono-hero': ['64px', { lineHeight: '1',    letterSpacing: '-0.04em', fontWeight: '600' }],
        'mono-2xl':  ['22px', { lineHeight: '1.1',  letterSpacing: '-0.02em', fontWeight: '600' }],
        'mono-xl':   ['20px', { lineHeight: '1.1',                            fontWeight: '600' }],
        'mono-lg':   ['15px', { lineHeight: '1.2',                            fontWeight: '600' }],
        'mono-md':   ['14px', { lineHeight: '1.2',                            fontWeight: '600' }],
        'mono-base': ['13px', { lineHeight: '1.2',                            fontWeight: '600' }],
        'mono-sm':   ['11px', { lineHeight: '1.2' }],
        'mono-xs':   ['10px', { lineHeight: '1.2',  letterSpacing: '0.06em' }],
        'mono-nano': ['9px',  { lineHeight: '1.2',  letterSpacing: '0.06em' }],
      },

      // Extend Tailwind's default 4-based scale for the values used in the
      // handoff that don't line up with the default half-steps.
      spacing: {
        '4.5':  '18px',  // sparkline card padding, several field paddings
        '5.5':  '22px',  // form field vertical gap
        '22.5': '90px',  // observation textarea height
      },

      borderRadius: {
        'r7':  '7px',
        'r8':  '8px',
        'r10': '10px',
        'r12': '12px',
        'r14': '14px',
        'r38': '38px',   // phone frame inner (design canvas only)
        'r48': '48px',   // phone frame outer (design canvas only)
      },

      boxShadow: {
        'cta':          '0 8px 24px rgba(0,255,135,0.2)',
        'fab':          '0 8px 20px rgba(0,255,135,0.3)',
        'glow-high':    '0 0 8px #00FF87',
        'phone-frame':  '0 40px 80px -20px rgba(0,0,0,0.6)',
      },

      keyframes: {
        'pulse-dot': {
          '0%, 100%': { opacity: '1' },
          '50%':      { opacity: '0.35' },
        },
        'pulse-ring': {
          '0%':       { opacity: '0.3', transform: 'scale(1)' },
          '100%':     { opacity: '0',   transform: 'scale(2.2)' },
        },
        'count-up': {
          '0%':   { opacity: '0', transform: 'translateY(4px)' },
          '100%': { opacity: '1', transform: 'translateY(0)' },
        },
        'card-exit': {
          '0%':   { opacity: '1', transform: 'translateX(0)' },
          '100%': { opacity: '0', transform: 'translateX(24px)' },
        },
      },

      animation: {
        'pulse-dot':  'pulse-dot 1.6s ease-in-out infinite',
        'pulse-ring': 'pulse-ring 2s ease-in-out infinite',
        'count-up':   'count-up 400ms ease-out',
        'card-exit':  'card-exit 200ms ease-out forwards',
      },

      backdropBlur: {
        nav: '20px',    // sticky bottom nav
      },

      screens: {
        // Mobile-first. Design canonical width is 390px; keep default
        // (unprefixed) styles targeting that. Add tablet / desktop above.
        'md': '768px',
        'xl': '1280px',
      },
    },
  },

  plugins: [
    // Add @tailwindcss/forms and @tailwindcss/typography when the scaffold
    // exists; keep the strategy: 'class' option on forms to avoid globally
    // overriding native controls.
  ],
};
