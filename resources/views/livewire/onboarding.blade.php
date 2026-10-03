<div class="max-w-md mx-auto">
    {{-- Step indicator -------------------------------------------------- --}}
    <div class="flex items-center justify-center gap-2 mb-8" aria-label="Onboarding progress">
        @foreach ([1, 2, 3] as $n)
            <span
                class="block rounded-full transition-colors {{ $n <= $step ? 'bg-green' : 'bg-border' }}"
                style="width: 24px; height: 4px;"
                aria-current="{{ $n === $step ? 'step' : 'false' }}"
            ></span>
        @endforeach
    </div>

    @if ($step === 1)
        <div class="text-center">
            <x-eyebrow color="green">Welcome</x-eyebrow>
            <h1 class="text-title text-text mt-2 mb-4">You're in.</h1>
            <p class="text-body text-text-mid leading-normal">
                ScoutEdge is a focused scouting log. Flag a read in 30 seconds,
                mark it Hit or Miss when the window closes, and let the numbers
                speak for themselves. No hype. No cached wins.
            </p>
        </div>

    @elseif ($step === 2)
        <div class="text-center">
            <x-eyebrow color="green">How you'll use it</x-eyebrow>
            @if (auth()->user()?->role === 'owner')
                <h1 class="text-title text-text mt-2 mb-4">You're the scout.</h1>
                <p class="text-body text-text-mid leading-normal">
                    File flags with a sport, player, confidence, and window.
                    When the window closes, mark the verdict. Your Board shows
                    what's still live; your Stats show hit rate over any range.
                </p>
            @else
                <h1 class="text-title text-text mt-2 mb-4">You'll see one card a day.</h1>
                <p class="text-body text-text-mid leading-normal">
                    At most three high-confidence reads, filed earliest, refreshed
                    each morning. No cluttered feeds. Reasoning stays gated —
                    what you see is the pick, not the workshop.
                </p>
            @endif
        </div>

    @else
        <div>
            <div class="text-center">
                <x-eyebrow color="green">Preferences</x-eyebrow>
                <h1 class="text-title text-text mt-2 mb-2">Which sports?</h1>
                <p class="text-body text-text-mid leading-normal mb-6">
                    Pick any that matter to you. You can change this later.
                </p>
            </div>

            <div class="grid grid-cols-4 gap-3 mb-2">
                @foreach (['MLB', 'NFL', 'NHL', 'NBA'] as $s)
                    @php $on = in_array($s, $sports, true); @endphp
                    <button
                        type="button"
                        wire:click="toggleSport('{{ $s }}')"
                        class="rounded-r12 py-3 border text-meta font-bold uppercase tracking-widest transition-colors
                               {{ $on
                                    ? 'bg-green/10 border-green/40 text-green'
                                    : 'bg-slate border-border text-text-mid hover:text-text' }}"
                        aria-pressed="{{ $on ? 'true' : 'false' }}"
                    >
                        {{ $s }}
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Action row ------------------------------------------------------ --}}
    <div class="mt-10 flex items-center justify-between gap-3">
        @if ($step > 1)
            <button
                type="button"
                wire:click="back"
                class="text-micro text-text-dim hover:text-text uppercase tracking-widest"
            >
                Back
            </button>
        @else
            <span></span>
        @endif

        @if ($step < 3)
            <x-primary-button type="button" wire:click="next">
                Next
            </x-primary-button>
        @else
            <x-primary-button type="button" wire:click="finish">
                Get started
            </x-primary-button>
        @endif
    </div>
</div>
