{{--
    nhl-pp-units-strip
    -------------------------------------------------------------------
    Per-game strip rendered BELOW the NHL game header and ABOVE the
    player list. Two columns on md+, stacked on mobile.

    Each column shows one team's PP1 / PP2 unit:
      · header "PP1 — {TEAM}" / "PP2 — {TEAM}"
      · HOT / NEUTRAL / COLD pill (green / slate / red)
      · xG/60 figure (mean-based proxy — eyebrow tagged "· proxy")
      · compact chip stack of unit members: "Name POS"

    Null unit → section hides silently (no PP TOI data for that team).

    See NhlPowerPlayUnitsService for the proxy honesty note. The source
    label starts with "proxy" so this view suffixes the eyebrow " ·
    proxy" (same honesty treatment as the line-chemistry drawer and the
    NFL usage/defense eyebrows).
--}}
@props([
    'units' => [],
    'homeTeam' => '',
    'awayTeam' => '',
])

@php
    $home = (string) $homeTeam;
    $away = (string) $awayTeam;
    $homeUnits = $units['home'] ?? null;
    $awayUnits = $units['away'] ?? null;

    // Belt-and-suspenders: a stale pre-v19 cache could hand us a
    // non-DTO value here. Treat anything that isn't the DTO as null so
    // the strip hides rather than crashing on property access.
    $homeUnits = $homeUnits instanceof \App\Dtos\NhlPowerPlayUnits ? $homeUnits : null;
    $awayUnits = $awayUnits instanceof \App\Dtos\NhlPowerPlayUnits ? $awayUnits : null;

    // Entire strip hides when neither side has data.
    $hasAny = $homeUnits !== null || $awayUnits !== null;

    $isProxy = ($homeUnits && str_starts_with(strtolower($homeUnits->sourceLabel), 'proxy'))
            || ($awayUnits && str_starts_with(strtolower($awayUnits->sourceLabel), 'proxy'));

    // Format a single unit member as "Lastname POS" — compact chip body.
    $chipFor = function (array $p): string {
        $name = (string) ($p['name'] ?? '');
        $pos  = (string) ($p['position'] ?? '');
        $last = $name;
        if (str_contains($name, ' ')) {
            $parts = explode(' ', $name);
            $last = (string) array_pop($parts);
        }
        return trim($last.' '.$pos);
    };

    $tagClasses = fn (string $tag): string => match (strtoupper($tag)) {
        'HOT'     => 'bg-green/15 text-green border-green/40',
        'COLD'    => 'bg-red/15 text-red border-red/40',
        'NEUTRAL' => 'bg-slate-mid/60 text-text-mid border-border-soft',
        default   => 'bg-slate-mid/60 text-text-mid border-border-soft',
    };
@endphp

@if($hasAny)
    <div class="px-4 py-3 border-b border-border-soft bg-slate/20">
        <div class="flex items-baseline justify-between gap-2 mb-2">
            <div class="text-eyebrow uppercase text-text-mid tracking-widest">
                Power-Play Units
                @if($isProxy)
                    <span class="ml-1 text-text-dim normal-case tracking-normal"
                          title="NHL's public feed doesn't ship real PP on-ice xG; this is a per-game xG mean of the unit's skaters scaled to a per-60 estimate.">
                        · proxy
                    </span>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
            @foreach ([
                ['side' => 'away', 'team' => $away, 'units' => $awayUnits],
                ['side' => 'home', 'team' => $home, 'units' => $homeUnits],
            ] as $col)
                @php $u = $col['units']; $team = (string) $col['team']; @endphp
                @if($u !== null)
                    <div class="rounded-r10 border border-border-soft bg-slate/40 p-2 space-y-2">
                        {{-- PP1 --}}
                        @if(!empty($u->pp1))
                            <div>
                                <div class="flex items-center justify-between gap-2 mb-1">
                                    <div class="font-mono text-nano uppercase tracking-widest text-text-mid">
                                        PP1 — <span class="text-text">{{ $team }}</span>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="font-mono text-mono-sm text-text">
                                            {{ number_format((float) $u->pp1XgPer60, 1) }}
                                            <span class="text-nano text-text-dim normal-case">xG/60</span>
                                        </span>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded-r7 border
                                                     text-nano uppercase tracking-widest font-semibold
                                                     {{ $tagClasses($u->pp1Tag) }}">
                                            {{ $u->pp1Tag }}
                                        </span>
                                    </div>
                                </div>
                                <div class="text-meta text-text-strong leading-snug break-words">
                                    @foreach ($u->pp1 as $p)
                                        <span>{{ $chipFor((array) $p) }}</span>@if(!$loop->last)<span class="text-text-dim"> · </span>@endif
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- PP2 --}}
                        @if(!empty($u->pp2))
                            <div>
                                <div class="flex items-center justify-between gap-2 mb-1">
                                    <div class="font-mono text-nano uppercase tracking-widest text-text-mid">
                                        PP2 — <span class="text-text">{{ $team }}</span>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="font-mono text-mono-sm text-text">
                                            {{ number_format((float) $u->pp2XgPer60, 1) }}
                                            <span class="text-nano text-text-dim normal-case">xG/60</span>
                                        </span>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded-r7 border
                                                     text-nano uppercase tracking-widest font-semibold
                                                     {{ $tagClasses($u->pp2Tag) }}">
                                            {{ $u->pp2Tag }}
                                        </span>
                                    </div>
                                </div>
                                <div class="text-meta text-text-strong leading-snug break-words">
                                    @foreach ($u->pp2 as $p)
                                        <span>{{ $chipFor((array) $p) }}</span>@if(!$loop->last)<span class="text-text-dim"> · </span>@endif
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @endif
            @endforeach
        </div>
    </div>
@endif
