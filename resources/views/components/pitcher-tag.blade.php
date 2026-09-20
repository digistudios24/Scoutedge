@props([
    'type'     => 'NEUTRAL',   // ATTACK | TARGET | NEUTRAL | AVOID
    'hr9'      => null,        // optional float — season HR/9 of the pitcher (MLB)
    'subtitle' => null,        // optional trailing string — e.g. NFL "#9 vs RB"
])

@php
    $t = strtoupper((string) $type);
    $palette = [
        // ATTACK = green (the hitter should attack — pitcher/defense gives up
        // lots of HRs/TDs). AVOID = red (skip — matchup is bad for the hitter).
        // This matches the semantics HrScoreService/TdScoreService encode and
        // the color language pick-analysis-drawer already uses.
        'ATTACK'  => ['cls' => 'bg-green/15 text-green-dim border-green/30', 'label' => 'ATTACK'],
        'TARGET'  => ['cls' => 'bg-amber/15 text-amber border-amber/40',     'label' => 'TARGET'],
        'NEUTRAL' => ['cls' => 'bg-slate-mid/60 text-text-mid border-border-soft', 'label' => 'NEUTRAL'],
        'AVOID'   => ['cls' => 'bg-red/15 text-red border-red/40',           'label' => 'AVOID'],
    ];
    $cfg = $palette[$t] ?? $palette['NEUTRAL'];
    $hr9Fmt = is_numeric($hr9) ? number_format((float) $hr9, 2, '.', '') : null;
    $subFmt = ($subtitle !== null && trim((string) $subtitle) !== '') ? (string) $subtitle : null;
@endphp

@php
    // ATTACK only — subtle green breathing glow every 3s to signal "hit this
    // pitcher / defense". Class defined in today.blade.php's <style> block.
    $breathe = $t === 'ATTACK' ? 'attack-breathe' : '';
@endphp
<span
    {{ $attributes->merge([
        'class' => "inline-flex items-center gap-1.5 px-2 py-0.5 rounded-r7 border text-nano uppercase tracking-widest font-semibold {$cfg['cls']} {$breathe}",
    ]) }}
>
    <span>{{ $cfg['label'] }}</span>
    @if($hr9Fmt !== null)
        <span class="font-mono text-mono-nano opacity-80">· {{ $hr9Fmt }} HR/9</span>
    @elseif($subFmt !== null)
        <span class="font-mono text-mono-nano opacity-80">· {{ $subFmt }}</span>
    @endif
</span>
