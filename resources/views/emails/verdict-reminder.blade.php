@component('mail::message')
# ScoutEdge — verdicts waiting

Hi {{ $owner->name }},

You have **{{ $flags->count() }}** {{ Str::plural('flag', $flags->count()) }} whose conversion window has closed but still needs a Hit or Miss call. Every unresolved flag will expire (and drop out of your hit-rate) if you don't decide it.

@foreach ($flags as $flag)
---

**{{ $flag->player_name }}** &middot; {{ $flag->team }} &middot; {{ strtoupper($flag->sport->value) }}
Confidence: {{ ucfirst($flag->confidence_tier->value) }} &middot; Filed {{ (int) $flag->flagged_date->diffInDays(now()) }} {{ Str::plural('day', (int) $flag->flagged_date->diffInDays(now())) }} ago

@component('mail::button', ['url' => route('flags.edit', $flag), 'color' => 'success'])
Mark Hit
@endcomponent

@component('mail::button', ['url' => route('flags.edit', $flag), 'color' => 'error'])
Mark Miss
@endcomponent

[Edit this flag]({{ route('flags.edit', $flag) }})

@endforeach

---

Buttons take you into the app to confirm the call — nothing is decided by clicking a link (spam scanners prefetch, so we never auto-verdict from email).

Thanks,
The ScoutEdge nightly sweep
@endcomponent
