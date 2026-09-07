{{-- The 9:41 + signal/battery bar copied 1:1 from ScoutEdge.dc.html (SVG glyphs). --}}
<div {{ $attributes->merge(['class' => 'flex justify-between items-center px-8 pt-4 pb-2 text-text']) }}
     style="font-size: 14px; font-weight: 600;">
    <span>9:41</span>
    <div class="flex gap-1.5 items-center">
        <svg width="18" height="10" viewBox="0 0 18 10" fill="none" aria-hidden="true">
            <rect x="0"  y="2" width="3" height="6" rx="0.5" fill="#F0F4FF"/>
            <rect x="5"  y="0" width="3" height="8" rx="0.5" fill="#F0F4FF"/>
            <rect x="10" y="4" width="3" height="4" rx="0.5" fill="#F0F4FF" opacity="0.4"/>
            <rect x="15" y="6" width="3" height="2" rx="0.5" fill="#F0F4FF" opacity="0.4"/>
        </svg>
        <svg width="24" height="12" viewBox="0 0 24 12" fill="none" aria-hidden="true">
            <rect x="1"  y="1" width="19" height="10" rx="2.5" stroke="#F0F4FF" stroke-opacity="0.6" fill="none"/>
            <rect x="3"  y="3" width="14" height="6"  rx="1"   fill="#00FF87"/>
            <rect x="21" y="4" width="1.5" height="4" rx="0.5" fill="#F0F4FF" opacity="0.6"/>
        </svg>
    </div>
</div>
