@php
    $inviteOnly = (bool) config('scoutedge.invite_required', true);
    $picksCtaHref = auth()->check()
        ? route('billing.checkout', ['plan' => 'picks'])
        : ($inviteOnly ? route('login') : route('register', ['next' => 'picks']));
    $pct = static fn (?float $v, int $dp = 1) => $v === null ? '–' : number_format($v * 100, $dp).'%';
    $all = $windows['All time'];
    $hasRecord = ($all['picks']['n'] ?? 0) > 0;
    $sportLabel = $sports[$sport] ?? strtoupper($sport);
    $unit = $sport === 'nhl' ? 'G' : 'TD';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<title>Verified track record &middot; ScoutEdge</title>
<meta name="description" content="Every ScoutEdge model pick, locked before the first game and graded from the box score. Hits, misses and voids, nothing hidden.">
<meta name="robots" content="index, follow">
<link rel="canonical" href="{{ url('/record') }}">
<link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --canvas:#05070E; --navy:#0A0E1A; --slate:#141928;
  --green:#00FF87; --amber:#FFB547; --red:#FF5C5C;
  --text:#F0F4FF; --text-strong:#B8C0D0; --text-mid:#8892A4; --text-dim:#5A6378;
  --line:rgba(255,255,255,.07); --line-2:rgba(255,255,255,.12);
  --mono:'JetBrains Mono',ui-monospace,monospace;
}
*{box-sizing:border-box;margin:0;padding:0}
body{background:var(--canvas);color:var(--text);font-family:'Space Grotesk',system-ui,sans-serif;font-size:16px;line-height:1.6;-webkit-font-smoothing:antialiased}
.mono{font-family:var(--mono);font-feature-settings:"tnum"}
a{color:var(--green);text-decoration:none}
a:hover{color:#7CFFC0;text-decoration:underline}
.wrap{max-width:1080px;margin:0 auto;padding:0 40px}
@media(max-width:700px){.wrap{padding:0 18px}}

nav{position:sticky;top:0;z-index:10;background:rgba(5,7,14,.82);backdrop-filter:blur(16px);border-bottom:1px solid var(--line)}
.nav-in{display:flex;align-items:center;justify-content:space-between;height:64px}
.logo{display:flex;align-items:center;gap:10px;color:var(--text);font-weight:600;font-size:17px;letter-spacing:-.02em}
.logo:hover{color:var(--text);text-decoration:none}
.logo-img{width:28px;height:28px;border-radius:50%;object-fit:cover}
.btn{display:inline-flex;align-items:center;gap:8px;padding:10px 18px;border-radius:10px;background:var(--green);color:var(--canvas);font-weight:600;font-size:14px}
.btn:hover{background:#7CFFC0;color:var(--canvas);text-decoration:none}

main{padding:56px 0 100px}
.eyebrow{font-family:var(--mono);font-size:12px;color:var(--text-mid);letter-spacing:.1em;text-transform:uppercase;margin-bottom:18px;display:inline-flex;align-items:center;gap:10px}
.eyebrow .d{width:7px;height:7px;border-radius:50%;background:var(--green)}
h1{font-size:clamp(38px,5.5vw,60px);font-weight:500;line-height:1.02;letter-spacing:-.04em;margin-bottom:20px}
.lede{font-size:18px;color:var(--text-strong);max-width:680px;margin-bottom:28px}

.tabs{display:flex;gap:8px;margin:8px 0 28px;flex-wrap:wrap}
.tab{font-family:var(--mono);font-size:13px;padding:8px 14px;border-radius:999px;border:1px solid var(--line-2);color:var(--text-mid)}
.tab:hover{color:var(--text);text-decoration:none;border-color:var(--text-dim)}
.tab.on{background:rgba(0,255,135,.1);border-color:rgba(0,255,135,.4);color:var(--green)}

.cards{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:18px}
@media(max-width:820px){.cards{grid-template-columns:1fr}}
.card{border:1px solid var(--line-2);border-radius:14px;padding:22px;background:var(--navy)}
.card .lbl{font-family:var(--mono);font-size:11px;letter-spacing:.12em;text-transform:uppercase;color:var(--text-mid);margin-bottom:12px}
.card .big{font-size:44px;font-weight:600;letter-spacing:-.03em;line-height:1}
.card .big small{font-size:18px;color:var(--text-mid);font-weight:500;margin-left:6px}
.card .rows{margin-top:14px;display:grid;gap:6px;font-size:14px;color:var(--text-strong)}
.card .rows div{display:flex;justify-content:space-between;gap:10px}
.card .rows b{font-family:var(--mono);font-weight:500;color:var(--text)}
.up{color:var(--green)} .down{color:var(--red)}

.tiers{border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:44px}
.tiers table{width:100%;border-collapse:collapse;font-size:14px}
.tiers th,.tiers td{padding:12px 16px;text-align:left;border-bottom:1px solid var(--line)}
.tiers th{font-family:var(--mono);font-weight:500;font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:var(--text-mid);background:var(--navy)}
.tiers tr:last-child td{border-bottom:0}
.tiers td.n{font-family:var(--mono)}

h2{font-size:22px;font-weight:600;letter-spacing:-.01em;margin:0 0 16px}
.day{border:1px solid var(--line-2);border-radius:14px;margin-bottom:14px;background:var(--navy);overflow:hidden}
.day-h{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 18px;border-bottom:1px solid var(--line)}
.day-h .t{font-weight:600}
.day-h .m{font-family:var(--mono);font-size:12px;color:var(--text-mid)}
.score{font-family:var(--mono);font-size:13px;padding:4px 10px;border-radius:999px;background:rgba(255,255,255,.05);color:var(--text-strong)}
.picks{list-style:none}
.picks li{display:grid;grid-template-columns:28px 1fr auto auto;gap:12px;align-items:center;padding:9px 18px;border-bottom:1px solid var(--line);font-size:14px}
.picks li:last-child{border-bottom:0}
.picks .r{font-family:var(--mono);font-weight:700;text-align:center}
.picks .who small{color:var(--text-mid);font-family:var(--mono);font-size:12px;margin-left:6px}
.picks .tier{font-family:var(--mono);font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:var(--text-mid)}
.picks .p{font-family:var(--mono);font-size:13px;color:var(--text-strong);min-width:48px;text-align:right}
.hit{color:var(--green)} .miss{color:var(--red)} .void{color:var(--text-dim)} .pend{color:var(--amber)}
.parlay{padding:12px 18px;border-top:1px dashed var(--line-2);font-size:14px;color:var(--text-strong);display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.parlay b{color:var(--text)}
.locked{padding:16px 18px;font-size:14px;color:var(--text-strong)}
.fp{font-family:var(--mono);font-size:12px;color:var(--text-dim);padding:10px 18px;border-top:1px solid var(--line);word-break:break-all}
.fp a{color:var(--text-mid)}

.empty{border:1px dashed var(--line-2);border-radius:14px;padding:28px;color:var(--text-strong);margin-bottom:40px}
.how{margin-top:56px;padding-top:36px;border-top:1px solid var(--line)}
.how ol{padding-left:20px;color:var(--text-strong);display:grid;gap:10px;max-width:760px}
.how ol b{color:var(--text);font-weight:500}
code{font-family:var(--mono);font-size:13px;background:rgba(255,255,255,.06);padding:2px 6px;border-radius:6px;color:var(--text)}
.cta{margin-top:44px;padding:28px;border:1px solid rgba(0,255,135,.3);border-radius:14px;background:linear-gradient(180deg,rgba(0,255,135,.06),rgba(0,255,135,0));display:flex;justify-content:space-between;align-items:center;gap:18px;flex-wrap:wrap}
.cta p{font-size:18px;color:var(--text)}
.disc{margin-top:28px;font-size:13px;color:var(--text-dim)}

footer{padding:36px 0;border-top:1px solid var(--line);font-size:13px;color:var(--text-dim);font-family:var(--mono)}
.foot-row{display:flex;justify-content:space-between;gap:24px;flex-wrap:wrap}
.foot-links a{color:var(--text-mid);margin-right:20px}
</style>
</head>
<body>
<nav>
  <div class="wrap nav-in">
    <a href="{{ url('/') }}" class="logo"><img src="{{ asset('images/scoutedge-logo.webp') }}" alt="" class="logo-img" width="28" height="28">ScoutEdge</a>
    <a href="{{ $picksCtaHref }}" class="btn">Get tonight's picks &rarr;</a>
  </div>
</nav>

<main class="wrap">
  <span class="eyebrow"><span class="d"></span>Verified track record</span>
  <h1>Every pick. Locked before the game.</h1>
  <p class="lede">The model's top 8 picks and its 3-leg parlay are locked {{ \App\Services\Record\TrackRecordService::LOCK_LEAD_MINUTES }} minutes before each day's first game, then graded from the official box score. Hits, misses and voids are all shown. Nothing is edited or removed.</p>

  <div class="tabs">
    @foreach($sports as $key => $label)
      <a href="{{ route('record', ['sport' => $key]) }}" class="tab {{ $key === $sport ? 'on' : '' }}">{{ $label }}</a>
    @endforeach
  </div>

  @if($hasRecord)
    <div class="cards">
      @foreach($windows as $label => $w)
        @php $s = $w['picks']; $edge = ($s['rate'] !== null && $w['baseline'] !== null) ? $s['rate'] - $w['baseline'] : null; @endphp
        <div class="card">
          <div class="lbl">{{ $label }}</div>
          <div class="big">{{ $pct($s['rate']) }}<small>{{ $s['hits'] }}/{{ $s['n'] }} hit</small></div>
          <div class="rows">
            <div><span>Model expected</span><b>{{ $pct($s['expected']) }}</b></div>
            @if($w['baseline'] !== null)
              <div><span>Average player</span><b>{{ $pct($w['baseline']) }}</b></div>
            @endif
            @if($w['parlay']['n'] > 0)
              <div><span>3-leg parlays</span><b>{{ $w['parlay']['hits'] }}/{{ $w['parlay']['n'] }} hit</b></div>
              <div><span>Parlay model expected</span><b>{{ $pct($w['parlay']['expected']) }}</b></div>
            @endif
            @if($w['voids'] > 0)
              <div><span>Voids (did not play)</span><b>{{ $w['voids'] }}</b></div>
            @endif
          </div>
        </div>
      @endforeach
    </div>

    @if(($all['tiers'] ?? []) !== [])
      <div class="tiers">
        <table>
          <thead><tr><th>Tier · all time</th><th>Picks</th><th>Hit</th><th>Hit rate</th><th>Model expected</th></tr></thead>
          <tbody>
            @foreach($all['tiers'] as $tier => $t)
              <tr>
                <td style="text-transform:capitalize">{{ $tier }}</td>
                <td class="n">{{ $t['n'] }}</td>
                <td class="n">{{ $t['hits'] }}</td>
                <td class="n {{ $t['rate'] >= $t['expected'] ? 'up' : 'down' }}">{{ $pct($t['rate']) }}</td>
                <td class="n">{{ $pct($t['expected']) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  @else
    <div class="empty">
      <b>The {{ $sportLabel }} record starts with the next game day.</b>
      Picks lock {{ \App\Services\Record\TrackRecordService::LOCK_LEAD_MINUTES }} minutes before the first game; the fingerprint appears here right away and the picks with their results the morning after.
    </div>
  @endif

  <h2>Day by day</h2>
  @forelse($days as $d)
    <div class="day">
      <div class="day-h">
        <div>
          <span class="t">{{ $d['label'] }}</span>
          <span class="m">&middot; {{ strtoupper($sport) }} &middot; {{ $d['games'] }} games &middot; Locked {{ $d['locked'] }}</span>
        </div>
        @if($d['graded'])
          <span class="score">{{ $d['hits'] }} of {{ $d['decided'] }} hit</span>
        @else
          <span class="score pend">Pending</span>
        @endif
      </div>

      @if($d['graded'])
        <ul class="picks">
          @foreach($d['top'] as $i => $p)
            <li>
              <span class="r {{ $p['result'] }}">{{ ['hit' => '✓', 'miss' => '✗', 'void' => '–'][$p['result']] ?? '·' }}</span>
              <span class="who">{{ $p['name'] }}<small>{{ $p['team'] }}{{ $p['matchup'] ? ' · '.$p['matchup'] : '' }}</small>
                @if($p['result'] === 'hit' && ($p['stat'] ?? 0) > 1)<small class="hit">{{ $p['stat'] }} {{ $unit }}</small>@endif
                @if($p['result'] === 'void')<small>did not play</small>@endif
              </span>
              <span class="tier">{{ $p['tier'] }}</span>
              <span class="p">{{ $pct($p['prob'], 0) }}</span>
            </li>
          @endforeach
        </ul>
        @if($d['parlay'] !== [])
          <div class="parlay">
            <b>3-leg parlay:</b>
            @foreach($d['parlay'] as $leg)
              <span>{{ $leg['name'] }} <span class="{{ $leg['result'] }}">{{ ['hit' => '✓', 'miss' => '✗', 'void' => '–'][$leg['result']] ?? '' }}</span></span>@if(! $loop->last)<span class="void">·</span>@endif
            @endforeach
            <span>&rarr; <b class="{{ $d['parlay_result'] }}">{{ ['hit' => 'Hit', 'miss' => 'Miss', 'void' => 'Void'][$d['parlay_result']] ?? '' }}</b></span>
            <span class="void">model {{ $pct($d['parlay_prob']) }}</span>
          </div>
        @endif
      @else
        <div class="locked">{{ $d['count'] }} picks and the 3-leg parlay are locked. They are revealed here with their results after the games are graded.</div>
      @endif

      <div class="fp">Fingerprint (SHA-256): {{ $d['hash'] }}
        @if($d['graded']) &middot; <a href="{{ route('record.json', ['sport' => $sport, 'date' => $d['date']]) }}">locked pick list</a>@endif
      </div>
    </div>
  @empty
    <div class="empty">No locked days yet.</div>
  @endforelse

  <section class="how">
    <h2>How verification works</h2>
    <ol>
      <li><b>Locked before the games.</b> {{ \App\Services\Record\TrackRecordService::LOCK_LEAD_MINUTES }} minutes before a day's first game, the top 8 picks by model chance and the 3-leg one-per-game parlay are written once and never changed. Games that already started are left out.</li>
      <li><b>Fingerprinted.</b> At lock, the page shows a SHA-256 fingerprint of the exact pick list. Changing a single name or percentage afterwards would change it.</li>
      <li><b>Revealed and graded.</b> The morning after, the picks appear with their results from the official box score. A pick hits when the player scores at least once; a player who did not play is a void and counts neither way.</li>
      <li><b>Check it yourself.</b> Each graded day links its locked pick list. Its SHA-256 must equal the fingerprint shown since lock: <code>curl -s {{ url('/record/'.$sport.'/YYYY-MM-DD.json') }} | sha256sum</code></li>
    </ol>
  </section>

  <div class="cta">
    <p>{{ (($days[0]['graded'] ?? true) === false) ? "Today's picks are already locked. Subscribers see them now." : "Get the model's picks every game day." }}</p>
    <a href="{{ $picksCtaHref }}" class="btn">Get tonight's picks &rarr;</a>
  </div>

  <p class="disc">Model chances are estimates, not guarantees. Past results do not guarantee future results. ScoutEdge is not a sportsbook and places no bets. 21+. Gambling problem? Call <a href="tel:1-800-426-2537">1-800-GAMBLER</a>.</p>
</main>

<footer>
  <div class="wrap foot-row">
    <span>&copy; {{ date('Y') }} ScoutEdge</span>
    <span class="foot-links">
      <a href="{{ route('legal.terms') }}">Terms</a>
      <a href="{{ route('legal.privacy') }}">Privacy</a>
      <a href="{{ route('contact') }}">Contact</a>
      <a href="{{ route('responsible-gambling') }}">Responsible Gambling</a>
    </span>
  </div>
</footer>
</body>
</html>
