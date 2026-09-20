{{--
    Ambient background — starfield + aurora glow. Rendered fixed to the viewport
    behind everything else (z-0, pointer-events-none). Mount once per layout.

    Static composition — no drift animation (Tailwind-only rule prevents
    keyframes here). Two layers: a multi-radial "stars" fill, plus a soft
    aurora radial that hugs the top of the viewport.
--}}
<div aria-hidden="true"
     class="pointer-events-none fixed inset-0 z-0"
     style="background-image:
        radial-gradient(1px 1px at 20% 30%, rgba(255,255,255,0.35), transparent),
        radial-gradient(1px 1px at 80% 20%, rgba(0,255,135,0.35), transparent),
        radial-gradient(1px 1px at 60% 70%, rgba(255,255,255,0.25), transparent),
        radial-gradient(1px 1px at 30% 85%, rgba(167,139,250,0.35), transparent),
        radial-gradient(1.2px 1.2px at 90% 60%, rgba(255,255,255,0.3), transparent),
        radial-gradient(1px 1px at 15% 55%, rgba(96,165,250,0.3), transparent),
        radial-gradient(1px 1px at 45% 15%, rgba(255,255,255,0.2), transparent),
        radial-gradient(1px 1px at 70% 40%, rgba(255,255,255,0.2), transparent),
        radial-gradient(1px 1px at 25% 65%, rgba(0,255,135,0.25), transparent),
        radial-gradient(1px 1px at 85% 90%, rgba(255,255,255,0.25), transparent);"></div>

<div aria-hidden="true"
     class="pointer-events-none fixed left-1/2 -translate-x-1/2 -top-[200px] w-[1200px] h-[500px] max-w-full z-0"
     style="background:
        radial-gradient(ellipse at 30% 50%, rgba(0,255,135,0.09), transparent 60%),
        radial-gradient(ellipse at 70% 50%, rgba(167,139,250,0.07), transparent 60%);
        filter: blur(20px);"></div>
