{{--
    Cross-breakpoint page header.

    - Mobile (< md): renders the ORIGINAL header slot HTML so byte-for-byte
      parity with layouts.app is preserved. eyebrow + title (+ optional
      right-side numeric slot via `mobileMeta`).
    - Desktop (>= md): the "terminal" headline — mono date/sub line, big
      italic-accented headline, and an actions slot on the right.

    Props:
      :eyebrow      short caps label ("Active Board")
      :title        mobile h1 text ("12 flags open.")
      :accent       italic accent word for the desktop headline ("board.")
      :sub          desktop mono date/count line ("Sep 19 · 12 open · 3 verdict due")
      :desktopTitle text preceding the accent word ("The"). Defaults to $title.

    Slots:
      mobileMeta    right-side numeric block for the mobile header
      actions       right-aligned CTAs for the desktop header
--}}
@props([
    'eyebrow'      => '',
    'title'        => '',
    'accent'       => '',
    'sub'          => '',
    'desktopTitle' => null,
])

@php
    $desktopTitle = $desktopTitle ?? $title;
@endphp

{{-- MOBILE header — mirrors the old layouts.app <x-slot name="header"> shell. --}}
<header class="md:hidden px-6 pt-5 pb-4 border-b border-border">
    <div class="max-w-2xl mx-auto">
        <div class="flex justify-between items-start gap-4">
            <div>
                @if ($eyebrow !== '')
                    <x-eyebrow color="green" class="mb-2">{{ $eyebrow }}</x-eyebrow>
                @endif
                <h1 class="text-title text-text">{{ $title }}</h1>
            </div>
            {{ $mobileMeta ?? '' }}
        </div>
    </div>
</header>

{{-- DESKTOP header — terminal headline. --}}
<div class="hidden md:grid grid-cols-[1fr_auto] gap-6 items-end mb-10">
    <div>
        @if ($sub !== '')
            <div class="font-mono text-[11px] text-text-dim tracking-[0.14em] uppercase mb-3">{{ $sub }}</div>
        @endif
        <h1 class="text-[clamp(32px,4.5vw,52px)] font-medium tracking-[-0.03em] leading-[1.05] text-text">
            {{ $desktopTitle }}@if ($accent !== '')
                <span class="text-text-mid font-normal"
                      style="font-family: 'Instrument Serif', 'Times New Roman', serif; font-style: italic;">
                    {{ $accent }}
                </span>
            @endif
        </h1>
    </div>
    @isset($actions)
        <div class="flex items-center gap-2.5">
            {{ $actions }}
        </div>
    @endisset
</div>
