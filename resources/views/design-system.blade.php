{{--
    ScoutEdge — Design System Showcase
    Route: /design-system  (dev/staging only)
    Purpose: swatch-by-swatch verification that every token in tailwind.config.js
    renders as designed BEFORE any real screen is built.

    Owner: Yuki (frontend-developer) · Plan: docs/frontend/DESIGN-SYSTEM-SHOWCASE-PLAN.md
--}}
@php
    // -- Dummy flag data (no DB dependency) -----------------------------------
    $today = new \DateTime('today');
    $mkFlag = function (array $overrides = []) use ($today) {
        return array_merge([
            'player_name'             => 'Alex Bregman',
            'team'                    => 'HOU',
            'position'                => 'DH',
            'sport'                   => 'MLB',
            'observation_note'        => 'Called ropes off the Green Monster in warmups. Barrel% up sharply last 3 games.',
            'confidence_tier'         => 'high',
            'conversion_window_days'  => 1,
            'flagged_date'            => $today->format('Y-m-d'),
            'window_closes_at'        => $today->format('Y-m-d'),
            'verdict'                 => null,
            'verdict_date'            => null,
        ], $overrides);
    };

    $flagUrgent           = $mkFlag(['confidence_tier' => 'medium']);   // closes today → 0d
    $flagUrgentSecondary  = $mkFlag(['player_name' => 'Kyle Tucker', 'position' => 'RF', 'observation_note' => 'Timing back on breaking balls, launch angle correcting.']);
    $flagInWindow         = $mkFlag([
        'player_name' => 'Yordan Alvarez',
        'observation_note' => 'Squaring up differently — 3 of last 5 ABs.',
        'window_closes_at' => (new \DateTime('today'))->modify('+2 days')->format('Y-m-d'),
        'conversion_window_days' => 3,
    ]);
    $flagDecidedHit       = $mkFlag(['verdict' => 'hit']);
    $flagDecidedMiss      = $mkFlag(['verdict' => 'miss', 'confidence_tier' => 'medium']);
    $flagDecidedExpired   = $mkFlag(['verdict' => 'expired', 'confidence_tier' => 'watch']);
    $flagPick             = $mkFlag(['conversion_window_days' => 2]);

    // -- Color swatch data ----------------------------------------------------
    $colorGroups = [
        'Backgrounds' => [
            ['canvas',     '#05070E',                 'bg-canvas'],
            ['navy',       '#0A0E1A',                 'bg-navy'],
            ['slate',      '#141928',                 'bg-slate'],
            ['slate-mid',  '#1E2538',                 'bg-slate-mid'],
            ['slate-edge', '#252D42',                 'bg-slate-edge'],
        ],
        'Accents' => [
            ['green',      '#00FF87',                 'bg-green'],
            ['green-dim',  '#00C869',                 'bg-green-dim'],
            ['green-glow', 'rgba(0,255,135,0.12)',    'bg-green-glow'],
            ['amber',      '#FFB547',                 'bg-amber'],
            ['red',        '#FF5C5C',                 'bg-red'],
            ['watch',      '#6B7A99',                 'bg-watch'],
        ],
        'Text' => [
            ['text',        '#F0F4FF',                'bg-text'],
            ['text-strong', '#B8C0D0',                'bg-text-strong'],
            ['text-mid',    '#8892A4',                'bg-text-mid'],
            ['text-dim',    '#4D5568',                'bg-text-dim'],
        ],
        'Borders' => [
            ['border',       'rgba(255,255,255,0.05)', 'bg-border'],
            ['border-soft',  'rgba(255,255,255,0.08)', 'bg-border-soft'],
        ],
        'Semantic aliases' => [
            ['tier-high',    '#00FF87 → green', 'bg-tier-high'],
            ['tier-medium',  '#FFB547 → amber', 'bg-tier-medium'],
            ['tier-watch',   '#6B7A99 → watch', 'bg-tier-watch'],
            ['verdict-hit',  '#00FF87 → green', 'bg-verdict-hit'],
            ['verdict-miss', '#FF5C5C → red',   'bg-verdict-miss'],
        ],
    ];

    // -- Typography specimens -------------------------------------------------
    $uiSpec = [
        ['text-title',   'File a read.',                                                   '26px · 600 · -0.02em'],
        ['text-card-lg', 'Alex Bregman',                                                    '17px · 600 · -0.01em'],
        ['text-card',    'Alex Bregman',                                                    '15px · 600 · -0.01em'],
        ['text-body',    'Called ropes off the Green Monster in warmups.',                  '13px · 400'],
        ['text-meta',    'MLB · 8',                                                          '12px · 500'],
        ['text-micro',   'MON · SEP 6 · 9:41 PM',                                            '11px · 500 · 0.06em'],
        ['text-eyebrow', 'NEW FLAG',                                                         '10px · 600 · 0.14em'],
        ['text-nano',    'DAY(S)',                                                           '9px · 600 · 0.08em'],
    ];
    $monoSpec = [
        ['text-mono-hero', '27.4', '64px · 600 · -0.04em'],
        ['text-mono-2xl',  '0d',   '22px · 600 · -0.02em'],
        ['text-mono-xl',   '03',   '20px · 600'],
        ['text-mono-lg',   '73',   '15px · 600'],
        ['text-mono-md',   '47%',  '14px · 600'],
        ['text-mono-base', 'HOU · DH', '13px · 600'],
        ['text-mono-sm',   'HOU · DH', '11px · 400'],
        ['text-mono-xs',   'HOU · DH', '10px · 400 · 0.06em'],
        ['text-mono-nano', 'SEP 6',    '9px · 400 · 0.06em'],
    ];

    // 30-point mild uptrend sparkline (verbatim from ScoutEdge.dc.html)
    $sparkPath = "M0,45 L23,42 L46,48 L69,40 L92,35 L115,38 L138,30 L161,32 L184,25 L207,28 L230,20 L253,22 L276,18 L299,15 L320,12";
    $sparkFill = $sparkPath . " L320,70 L0,70 Z";
@endphp
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">

    <title>Design System · ScoutEdge</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        .phone-scroll::-webkit-scrollbar { width: 0; }
    </style>
</head>
<body class="font-sans text-text antialiased bg-canvas min-h-screen">

<div class="max-w-6xl mx-auto px-6 py-10">

    {{-- ═════════════════════════════ HEADER ═════════════════════════════ --}}
    <header class="mb-12">
        <div class="flex items-baseline gap-4 mb-2">
            <x-eyebrow color="green">ScoutEdge · design system</x-eyebrow>
            <div class="flex-1 h-px bg-border-soft"></div>
            <div class="text-nano uppercase text-text-dim">DARK · MOBILE-FIRST · 390 × 844</div>
        </div>
        <h1 class="text-title text-text mb-2">Every token, every state.</h1>
        <p class="text-body text-text-mid max-w-2xl">
            Swatch-by-swatch verification of tailwind.config.js. If a color here does not match the
            designer's hex, we fix the config — not the pages. Not served in production.
        </p>
    </header>

    {{-- ═════════════════════════════ 2.1 COLOR SWATCHES ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.1 · Color swatches</x-eyebrow>

        @foreach($colorGroups as $groupName => $swatches)
            <div class="mb-8">
                <div class="text-meta text-text-mid mb-3">{{ $groupName }}</div>
                <div class="flex flex-wrap gap-4">
                    @foreach($swatches as [$name, $hex, $bg])
                        <div class="w-24">
                            <div class="text-nano uppercase text-text-mid mb-1 truncate">{{ $name }}</div>
                            <div class="w-20 h-20 rounded-r8 border border-border-soft {{ $bg }}"></div>
                            <div class="font-mono text-mono-xs text-text-dim mt-2 truncate">{{ $hex }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach
    </section>

    {{-- ═════════════════════════════ 2.2 TYPOGRAPHY ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.2 · Typography</x-eyebrow>

        <div class="mb-8">
            <div class="text-meta text-text-mid mb-3">Space Grotesk (UI)</div>
            <div class="bg-slate border border-border rounded-r12 divide-y divide-border">
                @foreach($uiSpec as [$cls, $sample, $spec])
                    <div class="grid grid-cols-12 gap-4 items-baseline px-5 py-4">
                        <div class="col-span-3 font-mono text-mono-xs text-text-dim">{{ $cls }}</div>
                        <div class="col-span-6 {{ $cls }} text-text">{{ $sample }}</div>
                        <div class="col-span-3 font-mono text-mono-xs text-text-dim text-right">{{ $spec }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        <div>
            <div class="text-meta text-text-mid mb-3">JetBrains Mono (numeric)</div>
            <div class="bg-slate border border-border rounded-r12 divide-y divide-border">
                @foreach($monoSpec as [$cls, $sample, $spec])
                    <div class="grid grid-cols-12 gap-4 items-baseline px-5 py-4">
                        <div class="col-span-3 font-mono text-mono-xs text-text-dim">{{ $cls }}</div>
                        <div class="col-span-6 font-mono {{ $cls }} text-text">{{ $sample }}</div>
                        <div class="col-span-3 font-mono text-mono-xs text-text-dim text-right">{{ $spec }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.3 TIER EXAMPLES ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.3 · Tier system</x-eyebrow>
        <div class="bg-slate border border-border rounded-r12 p-6">
            @foreach(['high' => 'HIGH · #00FF87', 'medium' => 'MEDIUM · #FFB547', 'watch' => 'WATCH · #6B7A99'] as $tier => $label)
                <div class="flex items-center gap-6 py-3">
                    <div class="w-24 text-eyebrow uppercase text-text-mid">{{ $tier }}</div>
                    <div class="flex items-center gap-4">
                        <x-tier-dot :tier="$tier" size="6" :srLabel="false" />
                        <x-tier-dot :tier="$tier" size="12" :srLabel="false" />
                        <x-tier-dot :tier="$tier" glow size="6" :srLabel="false" />
                    </div>
                    <div class="font-mono text-mono-xs text-text-dim">{{ $label }}</div>
                </div>
            @endforeach

            <div class="mt-6 grid grid-cols-3 gap-2 max-w-md">
                <button class="p-3 rounded-r12 text-left" style="background: rgba(0,255,135,0.10); border: 1px solid #00FF87;">
                    <x-tier-dot tier="high" glow :srLabel="false" size="6" />
                    <div class="text-body font-semibold text-text mt-2">High</div>
                    <div class="font-mono text-mono-nano text-green mt-0.5">TIER 1</div>
                </button>
                <button class="p-3 rounded-r12 text-left bg-slate border border-border">
                    <x-tier-dot tier="medium" :srLabel="false" size="6" />
                    <div class="text-body font-semibold text-text-mid mt-2">Medium</div>
                    <div class="font-mono text-mono-nano text-text-dim mt-0.5">TIER 2</div>
                </button>
                <button class="p-3 rounded-r12 text-left bg-slate border border-border">
                    <x-tier-dot tier="watch" :srLabel="false" size="6" />
                    <div class="text-body font-semibold text-text-mid mt-2">Watch</div>
                    <div class="font-mono text-mono-nano text-text-dim mt-0.5">TIER 3</div>
                </button>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.4 FLAG CARD VARIANTS ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.4 · FlagCard variants</x-eyebrow>

        <div class="grid md:grid-cols-2 gap-6 max-w-4xl">
            <div>
                <x-eyebrow class="mb-3">urgent · null · showActions</x-eyebrow>
                <x-flag-card :flag="$flagUrgent" variant="urgent" :showActions="true" />
            </div>
            <div>
                <x-eyebrow class="mb-3">urgent · hit</x-eyebrow>
                <x-flag-card :flag="array_merge($flagUrgent, ['verdict' => 'hit'])" variant="urgent" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">urgent · miss</x-eyebrow>
                <x-flag-card :flag="array_merge($flagUrgent, ['verdict' => 'miss'])" variant="urgent" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">urgent-secondary</x-eyebrow>
                <x-flag-card :flag="$flagUrgentSecondary" variant="urgent-secondary" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">in-window</x-eyebrow>
                <x-flag-card :flag="$flagInWindow" variant="in-window" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">decided · hit</x-eyebrow>
                <x-flag-card :flag="$flagDecidedHit" variant="decided" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">decided · miss</x-eyebrow>
                <x-flag-card :flag="$flagDecidedMiss" variant="decided" :showActions="false" />
            </div>
            <div>
                <x-eyebrow class="mb-3">decided · expired</x-eyebrow>
                <x-flag-card :flag="$flagDecidedExpired" variant="decided" :showActions="false" />
            </div>
            <div class="md:col-span-2">
                <x-eyebrow class="mb-3">pick-card · subscriber (reasoning redacted)</x-eyebrow>
                <x-flag-card :flag="$flagPick" variant="pick-card" :showActions="false" />
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.5 BUTTON STATES ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.5 · Buttons</x-eyebrow>
        <div class="bg-slate border border-border rounded-r12 p-6 space-y-6">

            <div>
                <div class="text-meta text-text-mid mb-3">Primary CTA</div>
                <div class="flex flex-wrap gap-3">
                    <button class="inline-flex items-center justify-center gap-2 px-6 py-4 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta">
                        <span>File Flag</span>
                        <span class="font-mono text-mono-sm opacity-60">↵</span>
                    </button>
                    <button class="inline-flex items-center justify-center gap-2 px-6 py-4 bg-green-dim text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta">
                        <span>File Flag</span>
                        <span class="font-mono text-mono-sm opacity-60">↵ hover</span>
                    </button>
                    <button disabled class="inline-flex items-center justify-center gap-2 px-6 py-4 bg-slate-edge text-text-dim rounded-r14 text-card uppercase font-bold tracking-widest cursor-not-allowed">
                        <span>File Flag</span>
                        <span class="font-mono text-mono-sm opacity-60">disabled</span>
                    </button>
                </div>
            </div>

            <div>
                <div class="text-meta text-text-mid mb-3">FAB · 48px</div>
                <button class="flex items-center justify-center bg-green text-canvas rounded-r14 shadow-fab"
                        style="width: 48px; height: 48px; font-size: 24px;">+</button>
            </div>

            <div>
                <div class="text-meta text-text-mid mb-3">Hit / Miss (from urgent flag card)</div>
                <div class="grid grid-cols-2 gap-2 max-w-sm">
                    <button class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-green border"
                            style="background: rgba(0,255,135,0.10); border-color: rgba(0,255,135,0.30);">
                        ✓ Hit
                    </button>
                    <button class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-red border"
                            style="background: rgba(255,92,92,0.05); border-color: rgba(255,92,92,0.25);">
                        ✕ Miss
                    </button>
                </div>
            </div>

            <div>
                <div class="text-meta text-text-mid mb-3">Filter chips</div>
                <div class="flex flex-wrap gap-2">
                    <x-filter-chip :active="true">All · 12</x-filter-chip>
                    <x-filter-chip>MLB · 8</x-filter-chip>
                    <x-filter-chip>NBA · 4</x-filter-chip>
                    <x-filter-chip>High · 5</x-filter-chip>
                </div>
            </div>

            <div>
                <div class="text-meta text-text-mid mb-3">Sport toggle · MLB active</div>
                <div class="grid grid-cols-3 gap-1.5 max-w-sm p-1 bg-slate rounded-r10 border border-border">
                    <button class="py-2.5 rounded-r7 bg-green text-canvas text-body font-semibold">MLB</button>
                    <button class="py-2.5 rounded-r7 bg-transparent text-text-mid text-body font-medium">NBA</button>
                    <button class="py-2.5 rounded-r7 bg-transparent text-text-dim text-body font-medium">NFL</button>
                </div>
            </div>

            <div>
                <div class="text-meta text-text-mid mb-3">Range segmented · 60d active</div>
                <div class="inline-flex gap-0.5 p-1 bg-slate border border-border rounded-r8">
                    <button class="px-3 py-1.5 rounded-r7 text-micro font-semibold text-text-dim">30d</button>
                    <button class="px-3 py-1.5 rounded-r7 bg-slate-mid text-text text-micro font-semibold">60d</button>
                    <button class="px-3 py-1.5 rounded-r7 text-micro font-semibold text-text-dim">90d</button>
                </div>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.6 SPARKLINE ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.6 · Sparkline</x-eyebrow>
        <div class="bg-slate border border-border rounded-r12 p-4.5 max-w-md">
            <div class="flex justify-between items-center mb-3">
                <x-eyebrow>Trend</x-eyebrow>
                <x-mono-number size="xs" color="watch">7-day rolling</x-mono-number>
            </div>
            <svg viewBox="0 0 320 70" style="width: 100%; height: 70px;" aria-hidden="true">
                <defs>
                    <linearGradient id="sparkGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%"   stop-color="#00FF87" stop-opacity="0.3"/>
                        <stop offset="100%" stop-color="#00FF87" stop-opacity="0"/>
                    </linearGradient>
                </defs>
                <line x1="0" y1="35" x2="320" y2="35" stroke="#252D42" stroke-width="1" stroke-dasharray="2,3"/>
                <path d="{{ $sparkPath }}" stroke="#00FF87" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="{{ $sparkFill }}" fill="url(#sparkGrad)"/>
                <circle cx="320" cy="12" r="3" fill="#00FF87"/>
                <circle cx="320" cy="12" r="6" fill="none" stroke="#00FF87" stroke-opacity="0.3" stroke-width="1" class="motion-safe:animate-pulse-ring"/>
            </svg>
            <div class="flex justify-between mt-1.5">
                <x-mono-number size="nano" color="text-dim">JUL 8</x-mono-number>
                <x-mono-number size="nano" color="text-dim">AUG 8</x-mono-number>
                <x-mono-number size="nano" color="text-dim">SEP 6</x-mono-number>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.7 PROGRESS BARS ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.7 · Progress bars · by-confidence rates</x-eyebrow>
        <div class="bg-slate border border-border rounded-r12 p-6 max-w-md space-y-4">
            @foreach([
                ['label' => 'Empty', 'pct' => 0,   'color' => 'text-dim', 'bar' => 'bg-text-dim'],
                ['label' => 'High',   'pct' => 34, 'color' => 'green',    'bar' => 'bg-green'],
                ['label' => 'Medium', 'pct' => 24, 'color' => 'text',     'bar' => 'bg-amber'],
                ['label' => 'Watch',  'pct' => 18, 'color' => 'text-mid', 'bar' => 'bg-watch'],
            ] as $row)
                <div class="grid gap-3 items-center" style="grid-template-columns: 90px 1fr 60px;">
                    <div class="flex items-center gap-2">
                        <span class="text-meta text-text">{{ $row['label'] }}</span>
                    </div>
                    <div class="h-1 bg-slate-edge rounded-full overflow-hidden">
                        <div class="h-full {{ $row['bar'] }} rounded-full"
                             style="width: {{ $row['pct'] }}%; transition: width 500ms cubic-bezier(0.2,0.8,0.2,1);"></div>
                    </div>
                    <x-mono-number size="md" :color="$row['color']" class="text-right block">{{ $row['pct'] }}%</x-mono-number>
                </div>
            @endforeach
        </div>
    </section>

    {{-- ═════════════════════════════ 2.8 LAYOUT PRIMITIVES ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.8 · Layout primitives</x-eyebrow>
        <div class="grid md:grid-cols-2 gap-6">

            <div class="bg-slate border border-border rounded-r12 p-6">
                <div class="text-meta text-text-mid mb-3">Eyebrows</div>
                <div class="space-y-2">
                    <x-eyebrow color="dim">NEW FLAG · dim</x-eyebrow>
                    <x-eyebrow color="green">ACTIVE BOARD · green</x-eyebrow>
                    <x-eyebrow color="amber">TODAY'S ATTENTION · amber</x-eyebrow>
                    <x-eyebrow color="slate">WATCH · slate</x-eyebrow>
                </div>
            </div>

            <div class="bg-slate border border-border rounded-r12 p-6">
                <div class="text-meta text-text-mid mb-3">Section dividers</div>
                <div class="space-y-4">
                    <x-section-divider color="amber" :pulse="true">Today's Attention</x-section-divider>
                    <x-section-divider color="border">In Window</x-section-divider>
                </div>
            </div>

            <div class="bg-slate border border-border rounded-r12 p-6">
                <div class="text-meta text-text-mid mb-3">Metric tiles</div>
                <div class="flex gap-6">
                    <x-metric-tile label="Logged"  value="73" />
                    <x-metric-tile label="Decided" value="58" />
                    <x-metric-tile label="Pending" value="15" color="amber" />
                </div>
            </div>

            <div class="bg-slate border border-border rounded-r12 p-6">
                <div class="text-meta text-text-mid mb-3">Delta pill · streak strip</div>
                <div class="flex items-center gap-6">
                    <div class="inline-flex items-center gap-1 px-2 py-1 rounded-r7 bg-green/10">
                        <svg width="8" height="8" viewBox="0 0 8 8" aria-hidden="true"><path d="M4 1L7 5H1L4 1Z" fill="#00FF87"/></svg>
                        <x-mono-number size="xs" color="green">+3.2</x-mono-number>
                    </div>
                    <div class="flex gap-1" aria-label="4 of 5 hits">
                        <div class="w-2.5 h-6 bg-green rounded-sm"></div>
                        <div class="w-2.5 h-6 bg-green rounded-sm"></div>
                        <div class="w-2.5 h-6 bg-green rounded-sm"></div>
                        <div class="w-2.5 h-6 bg-green rounded-sm"></div>
                        <div class="w-2.5 h-6 bg-slate-edge rounded-sm"></div>
                    </div>
                </div>
            </div>

            <div class="bg-slate border border-border rounded-r12 p-0 overflow-hidden md:col-span-2">
                <div class="p-6 pb-3">
                    <div class="text-meta text-text-mid mb-3">Phone status bar (used in phone-frame only)</div>
                </div>
                <div class="bg-navy">
                    <x-phone-status-bar />
                </div>
            </div>

            <div class="bg-slate border border-border rounded-r12 p-6 md:col-span-2">
                <div class="text-meta text-text-mid mb-3">Empty state</div>
                <div class="bg-navy rounded-r12">
                    <x-flag-empty-state />
                </div>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.9 RADIUS + SPACING + SHADOW ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.9 · Radius, spacing, shadow</x-eyebrow>

        <div class="bg-slate border border-border rounded-r12 p-6 mb-6">
            <div class="text-meta text-text-mid mb-3">Border radius</div>
            <div class="flex flex-wrap gap-4">
                @foreach(['r7' => '7px', 'r8' => '8px', 'r10' => '10px', 'r12' => '12px', 'r14' => '14px', '2xl' => '16px', 'r38' => '38px', 'r48' => '48px', 'full' => '9999px'] as $cls => $px)
                    <div class="flex flex-col items-center gap-2">
                        <div class="w-16 h-16 bg-slate-edge rounded-{{ $cls }}"></div>
                        <div class="font-mono text-mono-xs text-text-dim">rounded-{{ $cls }}</div>
                        <div class="font-mono text-mono-nano text-text-dim">{{ $px }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="bg-slate border border-border rounded-r12 p-6 mb-6">
            <div class="text-meta text-text-mid mb-3">Spacing scale (px)</div>
            <div class="flex flex-wrap gap-6 items-end">
                @foreach([4,6,8,10,12,14,16,18,20,22,24,28,32,48] as $px)
                    <div class="flex flex-col items-center gap-2">
                        <div class="bg-green" style="width: {{ $px }}px; height: 20px;"></div>
                        <div class="font-mono text-mono-nano text-text-dim">{{ $px }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="bg-slate border border-border rounded-r12 p-6">
            <div class="text-meta text-text-mid mb-4">Shadows (on navy)</div>
            <div class="bg-navy p-8 rounded-r12">
                <div class="flex flex-wrap gap-8">
                    <div class="flex flex-col items-center gap-3">
                        <div class="w-24 h-16 bg-green rounded-r12 shadow-cta"></div>
                        <div class="font-mono text-mono-xs text-text-dim">shadow-cta</div>
                    </div>
                    <div class="flex flex-col items-center gap-3">
                        <div class="w-16 h-16 bg-green rounded-r14 shadow-fab"></div>
                        <div class="font-mono text-mono-xs text-text-dim">shadow-fab</div>
                    </div>
                    <div class="flex flex-col items-center gap-3">
                        <div class="w-6 h-6 bg-green rounded-full shadow-glow-high"></div>
                        <div class="font-mono text-mono-xs text-text-dim">shadow-glow-high</div>
                    </div>
                    <div class="flex flex-col items-center gap-3">
                        <div class="w-24 h-16 bg-slate rounded-r14 shadow-phone-frame"></div>
                        <div class="font-mono text-mono-xs text-text-dim">shadow-phone-frame</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.10 ANIMATIONS ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.10 · Animations</x-eyebrow>
        <div class="bg-slate border border-border rounded-r12 p-6 flex flex-wrap gap-10 items-center">
            <div class="flex flex-col items-center gap-2">
                <span class="inline-block bg-amber rounded-full animate-pulse-dot" style="width: 12px; height: 12px;"></span>
                <div class="font-mono text-mono-xs text-text-dim">animate-pulse-dot</div>
            </div>
            <div class="flex flex-col items-center gap-2">
                <div class="relative w-6 h-6 flex items-center justify-center">
                    <span class="absolute inset-0 rounded-full border border-green animate-pulse-ring"></span>
                    <span class="w-2 h-2 bg-green rounded-full"></span>
                </div>
                <div class="font-mono text-mono-xs text-text-dim">animate-pulse-ring</div>
            </div>
            <div class="flex flex-col items-center gap-2">
                <span class="font-mono text-mono-hero text-green animate-count-up leading-none">27.4</span>
                <div class="font-mono text-mono-xs text-text-dim">animate-count-up</div>
            </div>
        </div>
    </section>

    {{-- ═════════════════════════════ 2.11 PHONE-FRAME PREVIEWS (3 SCREENS) ═════════════════════════════ --}}
    <section class="mb-16">
        <x-eyebrow color="amber" class="mb-4">2.11 · Screen previews (inline approximations · Yuki-2 builds the real Livewire)</x-eyebrow>

        <div class="flex flex-wrap gap-12 justify-center items-start">

            {{-- SCREEN 1 · FLAG LOG (approximation) --}}
            <x-phone-frame>
                <x-phone-status-bar />
                <div class="px-6 pt-5 pb-4">
                    <div class="flex justify-between items-start mb-4">
                        <div>
                            <x-eyebrow color="green" class="mb-1">New Flag</x-eyebrow>
                            <h2 class="text-title text-text">File a read.</h2>
                        </div>
                        <button class="w-8 h-8 rounded-r8 border border-border-soft text-text-mid" aria-label="Close">✕</button>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-tier-dot tier="high" size="6" :srLabel="false" />
                        <span class="text-micro uppercase text-text-dim">MON · SEP 6 · 9:41 PM</span>
                        <span class="text-slate-edge">·</span>
                        <x-mono-number size="sm" color="text-mid">auto</x-mono-number>
                    </div>
                </div>
                <div class="px-6 space-y-5.5">
                    <div>
                        <x-eyebrow class="mb-2.5">Sport</x-eyebrow>
                        <div class="grid grid-cols-3 gap-1.5 p-1 bg-slate rounded-r10 border border-border">
                            <button class="py-2.5 rounded-r7 bg-green text-canvas text-body font-semibold">MLB</button>
                            <button class="py-2.5 rounded-r7 text-text-mid text-body">NBA</button>
                            <button class="py-2.5 rounded-r7 text-text-dim text-body">NFL</button>
                        </div>
                    </div>
                    <div>
                        <x-eyebrow class="mb-2.5">Player</x-eyebrow>
                        <div class="relative">
                            <input type="text" value="Yordan Alvarez"
                                   class="w-full px-11 py-4 bg-slate border border-border-soft rounded-r12 text-card-lg text-text font-medium">
                            <div class="absolute left-3.5 top-1/2 -translate-y-1/2 text-text-dim">🔍</div>
                            <x-mono-number size="xs" color="text-dim" class="absolute right-3.5 top-1/2 -translate-y-1/2">HOU · DH</x-mono-number>
                        </div>
                    </div>
                    <div>
                        <div class="flex justify-between mb-2.5">
                            <x-eyebrow>What you saw</x-eyebrow>
                            <x-mono-number size="xs" color="text-dim">62 / 200</x-mono-number>
                        </div>
                        <textarea class="w-full p-4.5 bg-slate border border-border-soft rounded-r12 text-card text-text h-22.5 resize-none leading-normal">Squaring up differently — 3 of last 5 ABs.</textarea>
                    </div>
                </div>
                <div class="absolute bottom-0 left-0 right-0 px-6 py-5 pb-8"
                     style="background: linear-gradient(to top, #0A0E1A 60%, rgba(10,14,26,0));">
                    <button class="w-full py-4 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta flex items-center justify-center gap-2.5">
                        <span>File Flag</span>
                        <span class="font-mono text-mono-sm opacity-60">↵</span>
                    </button>
                </div>

                <x-slot:caption>
                    <div class="text-eyebrow uppercase text-text-dim">01 · Daily Flag Log</div>
                    <div class="text-meta text-watch mt-1">Under 30 seconds, one thumb.</div>
                </x-slot:caption>
            </x-phone-frame>

            {{-- SCREEN 2 · ACTIVE FLAGS (approximation) --}}
            <x-phone-frame>
                <x-phone-status-bar />
                <div class="px-6 pt-5 pb-4">
                    <div class="flex justify-between items-start">
                        <div>
                            <x-eyebrow color="green" class="mb-1">Active Board</x-eyebrow>
                            <h2 class="text-title text-text">12 flags open.</h2>
                        </div>
                        <div class="text-right">
                            <x-mono-number size="xl" color="amber" class="leading-none">03</x-mono-number>
                            <div class="text-nano uppercase text-amber mt-0.5">Verdict due</div>
                        </div>
                    </div>
                </div>
                <div class="flex gap-1.5 px-6 pb-5 overflow-x-auto">
                    <x-filter-chip :active="true">All · 12</x-filter-chip>
                    <x-filter-chip>MLB · 8</x-filter-chip>
                    <x-filter-chip>NBA · 4</x-filter-chip>
                    <x-filter-chip>High · 5</x-filter-chip>
                </div>
                <div class="px-6 pb-3">
                    <x-section-divider color="amber" :pulse="true">Today's Attention</x-section-divider>
                </div>
                <div class="px-6 space-y-2.5 pb-5">
                    <x-flag-card :flag="$flagUrgent" variant="urgent" :showActions="true" />
                    <x-flag-card :flag="$flagUrgentSecondary" variant="urgent-secondary" :showActions="false" />
                </div>
                <div class="px-6 pb-3">
                    <x-section-divider color="border">In Window</x-section-divider>
                </div>
                <div class="px-6 space-y-2">
                    <x-flag-card :flag="$flagInWindow" variant="in-window" :showActions="false" />
                </div>

                {{-- Fake bottom nav approximation --}}
                <div class="absolute bottom-0 left-0 right-0 px-8 pt-3 pb-7 border-t border-border backdrop-blur-nav flex justify-around items-center"
                     style="background: rgba(10,14,26,0.85);">
                    <div class="flex flex-col items-center gap-1 text-text">
                        <svg width="22" height="22" viewBox="0 0 22 22" fill="none">
                            <rect x="3" y="3" width="7" height="7" rx="1.5" fill="currentColor"/>
                            <rect x="12" y="3" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="3" y="12" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="12" y="12" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                        </svg>
                        <span class="text-nano uppercase">Board</span>
                    </div>
                    <button class="flex items-center justify-center bg-green text-canvas rounded-r14 shadow-fab"
                            style="width: 48px; height: 48px; font-size: 24px;">+</button>
                    <div class="flex flex-col items-center gap-1 text-text-dim">
                        <svg width="22" height="22" viewBox="0 0 22 22" fill="none">
                            <path d="M3 18V10M9 18V4M15 18V13M21 18H1" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                        <span class="text-nano uppercase">Stats</span>
                    </div>
                </div>

                <x-slot:caption>
                    <div class="text-eyebrow uppercase text-text-dim">02 · Active Flags</div>
                    <div class="text-meta text-watch mt-1">Command center. Urgent at the top.</div>
                </x-slot:caption>
            </x-phone-frame>

            {{-- SCREEN 3 · PERSONAL STATS (approximation) --}}
            <x-phone-frame>
                <x-phone-status-bar />
                <div class="px-6 pt-5 pb-5">
                    <div class="flex justify-between items-center">
                        <div>
                            <x-eyebrow color="green" class="mb-1">Performance</x-eyebrow>
                            <h2 class="text-title text-text">The record.</h2>
                        </div>
                        <div class="inline-flex gap-0.5 p-1 bg-slate border border-border rounded-r8">
                            <button class="px-2.5 py-1.5 rounded-r7 text-micro font-semibold text-text-dim">30d</button>
                            <button class="px-2.5 py-1.5 rounded-r7 bg-slate-mid text-text text-micro font-semibold">60d</button>
                            <button class="px-2.5 py-1.5 rounded-r7 text-micro font-semibold text-text-dim">90d</button>
                        </div>
                    </div>
                </div>

                <div class="mx-6 mb-5 p-6 bg-slate border border-border rounded-2xl relative overflow-hidden">
                    <div class="absolute top-0 right-0 pointer-events-none"
                         style="width: 120px; height: 120px; background: radial-gradient(circle, rgba(0,255,135,0.08) 0%, transparent 70%);"></div>
                    <div class="flex justify-between items-start mb-1">
                        <x-eyebrow>Hit rate · 60d</x-eyebrow>
                        <div class="inline-flex items-center gap-1 px-2 py-1 rounded-r7 bg-green/10">
                            <svg width="8" height="8" viewBox="0 0 8 8"><path d="M4 1L7 5H1L4 1Z" fill="#00FF87"/></svg>
                            <x-mono-number size="xs" color="green">+3.2</x-mono-number>
                        </div>
                    </div>
                    <div class="flex items-baseline gap-1.5 mt-2">
                        <x-mono-number size="hero" color="green" class="leading-none">27.4</x-mono-number>
                        <span class="text-mono-2xl text-green opacity-50 font-medium">%</span>
                    </div>
                    <div class="flex gap-4 mt-3.5 pt-3.5 border-t border-border">
                        <x-metric-tile label="Logged" value="73" />
                        <div class="w-px bg-border"></div>
                        <x-metric-tile label="Decided" value="58" />
                        <div class="w-px bg-border"></div>
                        <x-metric-tile label="Pending" value="15" color="amber" />
                    </div>
                </div>

                <div class="mx-6 mb-5 p-4.5 bg-slate border border-border rounded-r12">
                    <div class="flex justify-between items-center mb-3.5">
                        <x-eyebrow>Trend</x-eyebrow>
                        <x-mono-number size="xs" color="watch">7-day rolling</x-mono-number>
                    </div>
                    <svg viewBox="0 0 320 70" style="width: 100%; height: 70px;">
                        <defs>
                            <linearGradient id="sparkGrad2" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%"   stop-color="#00FF87" stop-opacity="0.3"/>
                                <stop offset="100%" stop-color="#00FF87" stop-opacity="0"/>
                            </linearGradient>
                        </defs>
                        <line x1="0" y1="35" x2="320" y2="35" stroke="#252D42" stroke-width="1" stroke-dasharray="2,3"/>
                        <path d="{{ $sparkPath }}" stroke="#00FF87" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="{{ $sparkFill }}" fill="url(#sparkGrad2)"/>
                        <circle cx="320" cy="12" r="3" fill="#00FF87"/>
                        <circle cx="320" cy="12" r="6" fill="none" stroke="#00FF87" stroke-opacity="0.3" stroke-width="1"/>
                    </svg>
                </div>

                <x-slot:caption>
                    <div class="text-eyebrow uppercase text-text-dim">03 · Personal Stats</div>
                    <div class="text-meta text-watch mt-1">The proof engine. Numbers-first.</div>
                </x-slot:caption>
            </x-phone-frame>
        </div>
    </section>

    <footer class="mt-16 pt-8 border-t border-border-soft">
        <div class="flex justify-between items-baseline">
            <x-eyebrow color="green">ScoutEdge · v0.1</x-eyebrow>
            <div class="text-nano uppercase text-text-dim">
                built from <span class="font-mono text-mono-xs">docs/frontend/DESIGN-SYSTEM.md</span>
            </div>
        </div>
    </footer>

</div>

</body>
</html>
