@component('mail::message')
# Your ScoutEdge morning.

@if($name)
Hey **{{ $name }}** — here's {{ $summary['subject_date'] }}.
@else
Here's {{ $summary['subject_date'] }}.
@endif

@component('mail::panel')
**{{ $summary['sport_count'] }}** {{ $summary['sport_count'] === 1 ? 'slate' : 'slates' }} · **{{ $summary['total_games'] }}** {{ $summary['total_games'] === 1 ? 'game' : 'games' }} tonight
@endcomponent

@if($summary['yesterday'])
### Yesterday
You logged **{{ $summary['yesterday']['flags'] }}** flags · **{{ $summary['yesterday']['hits'] }}** hits · **{{ $summary['yesterday']['misses'] }}** misses
@if($summary['yesterday']['rate'] !== null)
· **{{ number_format($summary['yesterday']['rate'] * 100, 0) }}%**
@endif
@endif

@if(!empty($summary['hot_patterns']))
### 🧠 Your hot patterns
<small>Patterns from your logged flags · last {{ $summary['window_days'] ?? 60 }} days</small>

@foreach($summary['hot_patterns'] as $pattern)
- When you flag **{{ $pattern['label'] }}**: **{{ number_format($pattern['rate'] * 100, 0) }}%** hits · <small>{{ $pattern['sample'] }} samples</small>
@endforeach
@endif

@foreach($summary['sports'] as $sport)
### {{ $sport['emoji'] }} {{ $sport['label'] }}
@foreach($sport['picks'] as $pick)
**{{ $pick['rank'] }}.** {{ $pick['name'] }} · {{ $pick['team'] }} · **{{ $pick['score'] }}** score{{ $pick['opponent'] ? ' · vs '.$pick['opponent'] : '' }}{{ $pick['context'] ? ' ['.$pick['context'].']' : '' }}
@endforeach

@endforeach

@component('mail::button', ['url' => rtrim(config('app.url'), '/').'/today'])
See the full slate
@endcomponent

Keep filing reads.

— ScoutEdge

<small>Not interested in the morning email? [Unsubscribe]({{ $summary['unsubscribe_url'] }}) — one click, no login.</small>
@endcomponent
