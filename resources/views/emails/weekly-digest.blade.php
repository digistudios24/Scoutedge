@component('mail::message')
# Your week on the log.

Hey **{{ $name }}** — here's the 7-day view for {{ $summary['week_start'] }} → {{ $summary['week_end'] }}.

@component('mail::panel')
**{{ $summary['flags_logged'] }}** flags logged · **{{ $summary['flags_decided'] }}** decided
@if($summary['hit_rate'] !== null)
· **{{ number_format($summary['hit_rate'] * 100, 1) }}%** hit rate
@endif
@if($summary['units_result'] !== null)

**{{ $summary['units_result'] >= 0 ? '+' : '' }}{{ number_format($summary['units_result'], 2) }} units** on the week
@endif
@endcomponent

@if($summary['top_hit'])
### Biggest hit
**{{ $summary['top_hit']['name'] }}** · {{ $summary['top_hit']['sport'] }}
@if($summary['top_hit']['units'] !== null)
+{{ number_format($summary['top_hit']['units'], 2) }} units
@endif
@endif

@if($summary['worst_miss'])
### Sharpest miss
**{{ $summary['worst_miss']['name'] }}** · {{ $summary['worst_miss']['sport'] }}
@if($summary['worst_miss']['units'] !== null)
{{ number_format($summary['worst_miss']['units'], 2) }} units
@endif
@endif

@if($summary['engine_mlb_rate'] !== null || $summary['engine_nfl_rate'] !== null)
### Engine calibration
@if($summary['engine_mlb_rate'] !== null)
- MLB podium hit rate: **{{ number_format($summary['engine_mlb_rate'] * 100, 1) }}%**
@endif
@if($summary['engine_nfl_rate'] !== null)
- NFL podium hit rate: **{{ number_format($summary['engine_nfl_rate'] * 100, 1) }}%**
@endif
@endif

@component('mail::button', ['url' => config('app.url').'/stats'])
Open /stats
@endcomponent

Keep filing reads.

— ScoutEdge
@endcomponent
