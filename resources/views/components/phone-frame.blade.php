{{--
    Design-canvas-only iPhone 14/15 frame. 390 x 844 inner, 12px bezel.
    Radii match ScoutEdge.dc.html: outer r48, inner r38.
--}}
<div class="inline-flex flex-col items-center gap-5">
    <div
        class="relative bg-navy rounded-r48 shadow-phone-frame p-3"
        style="width: 390px; height: 844px; box-shadow: 0 0 0 2px #1E2538, 0 40px 80px -20px rgba(0,0,0,0.6), 0 0 0 12px #05070E;"
    >
        {{-- Notch --}}
        <div
            class="absolute top-3 left-1/2 -translate-x-1/2 bg-canvas z-20"
            style="width: 120px; height: 32px; border-radius: 0 0 20px 20px;"
            aria-hidden="true"
        ></div>

        <div class="relative w-full h-full bg-navy rounded-r38 overflow-hidden phone-scroll">
            {{ $slot }}
        </div>
    </div>

    @isset($caption)
        <div class="text-center">
            {{ $caption }}
        </div>
    @endisset
</div>
