<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<title>Responsible Gambling &middot; ScoutEdge</title>
<meta name="description" content="Resources, warning signs, and support for problem gambling. If gambling is hurting you or someone you love, help is one call away.">
<meta name="robots" content="index, follow">
<link rel="canonical" href="{{ url('/responsible-gambling') }}">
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
html{scroll-behavior:smooth}
body{background:var(--canvas);color:var(--text);font-family:'Space Grotesk',system-ui,sans-serif;font-size:16px;line-height:1.65;-webkit-font-smoothing:antialiased}
.mono{font-family:var(--mono);font-feature-settings:"tnum"}
a{color:var(--green);text-decoration:none}
a:hover{color:#7CFFC0;text-decoration:underline}
::selection{background:var(--green);color:var(--canvas)}
.wrap{max-width:1280px;margin:0 auto;padding:0 40px}
@media(max-width:700px){.wrap{padding:0 20px}}

nav{position:sticky;top:0;z-index:10;background:rgba(5,7,14,.82);backdrop-filter:blur(16px);border-bottom:1px solid var(--line)}
.nav-in{display:flex;align-items:center;justify-content:space-between;height:68px}
.logo{display:flex;align-items:center;gap:10px;color:var(--text);font-weight:600;font-size:17px;letter-spacing:-.02em}
.logo:hover{color:var(--text);text-decoration:none}
.logo-img{width:28px;height:28px;border-radius:50%;object-fit:cover}
.back{font-family:var(--mono);font-size:13px;color:var(--text-mid)}
.back:hover{color:var(--text);text-decoration:none}

main{padding:72px 0 120px}
.doc{max-width:820px;margin:0 auto}
.eyebrow{font-family:var(--mono);font-size:12px;color:var(--text-mid);letter-spacing:.1em;text-transform:uppercase;margin-bottom:20px;display:inline-flex;align-items:center;gap:10px}
.eyebrow .d{width:7px;height:7px;border-radius:50%;background:var(--green)}
h1{font-size:clamp(40px,5.6vw,64px);font-weight:500;line-height:1;letter-spacing:-.04em;margin-bottom:28px;text-wrap:balance}
.lede{font-size:19px;line-height:1.55;color:var(--text-strong);margin-bottom:16px;text-wrap:pretty}
.lede b{color:var(--text);font-weight:500}
.stamp{display:inline-block;margin-top:8px;padding:6px 12px;border:1px solid var(--line-2);border-radius:4px;font-family:var(--mono);font-size:11px;color:var(--text-mid);letter-spacing:.1em;text-transform:uppercase}

h2{font-size:22px;font-weight:600;letter-spacing:-.01em;margin:56px 0 18px;padding-top:36px;border-top:1px solid var(--line);color:var(--text)}
h2:first-of-type{border-top:none;padding-top:0;margin-top:48px}
h2 .num{font-family:var(--mono);font-weight:500;font-size:12px;color:var(--text-dim);display:block;letter-spacing:.1em;margin-bottom:6px}
h3{font-size:16px;font-weight:600;margin:28px 0 10px;color:var(--text-strong)}
p{margin-bottom:16px;color:var(--text-strong)}
ul,ol{margin:12px 0 20px 22px;color:var(--text-strong)}
li{margin-bottom:10px}
li::marker{color:var(--green)}
strong,b{color:var(--text);font-weight:600}

/* Big "call this number" card */
.hero-call{margin:32px 0 8px;padding:28px 28px;border:1px solid var(--line-2);border-left:3px solid var(--green);border-radius:10px;background:linear-gradient(180deg,rgba(0,255,135,.04),rgba(0,255,135,0))}
.hero-call .lbl{font-family:var(--mono);font-size:12px;color:var(--text-mid);letter-spacing:.14em;text-transform:uppercase;margin-bottom:12px}
.hero-call .num{display:inline-block;font-family:var(--mono);font-size:clamp(32px,5vw,44px);font-weight:600;color:var(--green);letter-spacing:-.01em;line-height:1}
.hero-call .num:hover{color:#7CFFC0;text-decoration:none}
.hero-call .meta{margin-top:14px;font-size:14px;color:var(--text-mid)}

/* Resource cards */
.res{display:grid;gap:12px;margin:12px 0 20px}
.res a.card{display:block;padding:18px 22px;border:1px solid var(--line);border-radius:8px;background:var(--navy);transition:border-color .2s,transform .2s,background .2s;color:var(--text)}
.res a.card:hover{border-color:var(--green);transform:translateY(-1px);background:#0d1322;text-decoration:none}
.res .name{font-size:16px;font-weight:600;color:var(--text);margin-bottom:4px}
.res .what{font-size:14px;color:var(--text-mid)}
.res .how{display:inline-block;margin-top:8px;font-family:var(--mono);font-size:12px;color:var(--green);letter-spacing:.04em}

.note{margin:24px 0;padding:18px 22px;border-left:2px solid var(--amber);background:rgba(255,181,71,.06);font-size:14px;color:var(--text-strong);border-radius:0 6px 6px 0}
.note b{color:var(--amber)}

.updated{font-family:var(--mono);font-size:12px;color:var(--text-dim);letter-spacing:.06em;margin-top:72px;padding-top:28px;border-top:1px solid var(--line);text-transform:uppercase}

footer{padding:40px 0;border-top:1px solid var(--line);font-size:13px;color:var(--text-dim);font-family:var(--mono)}
.foot-row{display:flex;justify-content:space-between;gap:24px;flex-wrap:wrap}
.foot-links a{color:var(--text-mid);margin-right:22px}
.foot-links a:last-child{margin-right:0}
.foot-links a:hover{color:var(--text);text-decoration:none}
</style>
</head>
<body>
<nav>
  <div class="wrap nav-in">
    <a href="{{ url('/') }}" class="logo"><img src="{{ asset('images/scoutedge-logo.webp') }}" alt="" class="logo-img" width="28" height="28">ScoutEdge</a>
    <a href="{{ url('/') }}" class="back">&larr; Back to home</a>
  </div>
</nav>

<main class="wrap">
  <article class="doc">
    <span class="eyebrow"><span class="d"></span>Support &middot; You're not alone</span>
    <h1>Responsible gambling</h1>
    <p class="lede">If betting has stopped being fun, or someone you love is hurting because of it, <b>help is available right now</b>, confidential and free. The sections below are a starting point.</p>
    <span class="stamp mono">21+ only</span>

    <div class="hero-call">
      <div class="lbl">National Problem Gambling Helpline &middot; 24/7, free, confidential</div>
      <a href="tel:1-800-426-2537" class="num">1-800-GAMBLER</a>
      <div class="meta">Call or text. Available in English and Spanish, 24 hours a day, every day of the year.</div>
    </div>

    <h2><span class="num">01</span>Our commitment</h2>
    <p>ScoutEdge is a <b>scouting log</b>. It helps a user record what they saw before a game and track whether their reads were worth the paper they were written on. It is not a sportsbook, it does not take wagers, and it is <b>not advice to bet</b>.</p>
    <p>We built it to make a bettor more honest with themselves, not to push anyone to bet more. If you decide to wager on something you file here, that is your call, made with money you can afford to lose, through a licensed operator you chose for yourself.</p>
    <p>If the Service ever stops being fun or starts pulling you somewhere you don't want to go, step away. The hit-rate record will still be here when you come back. If you want to stay away, email us and we'll close the account.</p>

    <h2><span class="num">02</span>Warning signs</h2>
    <p>Problem gambling doesn't look the same for everyone, but these are patterns worth paying attention to. If any of them sound familiar, in you or someone close to you, it is worth talking to one of the resources below.</p>
    <ul>
      <li><b>Chasing losses.</b> Betting more, or bigger, to win back what you just lost.</li>
      <li><b>Hiding bets.</b> Keeping the size, frequency, or outcomes of your gambling secret from the people in your life.</li>
      <li><b>Borrowing to bet.</b> Using money meant for rent, groceries, bills, or savings, or borrowing from a bank, credit card, or another person to fund wagers.</li>
      <li><b>Can't stop when you plan to.</b> Setting a stop-loss or a session limit and running past it, repeatedly.</li>
      <li><b>Betting to feel normal.</b> Needing to have action to feel okay, or feeling anxious, irritable, or depressed when you can't bet.</li>
      <li><b>Lying about it.</b> Minimizing the time or money spent when a partner, family member, or friend asks.</li>
      <li><b>Costs piling up outside the money.</b> Sleep, work, school, relationships, physical health, or hobbies suffering because of time or attention given to gambling.</li>
      <li><b>Thoughts of self-harm.</b> If gambling is leading you toward thoughts of hurting yourself, call or text <a href="tel:988">988</a> (Suicide and Crisis Lifeline, US) right now.</li>
    </ul>

    <h2><span class="num">03</span>Where to turn</h2>
    <p>These organizations are free, confidential, and run by people who understand problem gambling. You don't need to be in crisis to reach out.</p>
    <div class="res">
      <a class="card" href="tel:1-800-426-2537">
        <div class="name">National Problem Gambling Helpline</div>
        <div class="what">24/7 confidential helpline run by the National Council on Problem Gambling. Call or text in English or Spanish. Connects you with local resources.</div>
        <div class="how">1-800-GAMBLER &middot; call or text</div>
      </a>
      <a class="card" href="https://www.ncpgambling.org/help-treatment/" target="_blank" rel="noopener noreferrer">
        <div class="name">National Council on Problem Gambling (NCPG)</div>
        <div class="what">Education, screening tools, a treatment-provider directory, and state-by-state resources. A good first stop if you want to understand what you're dealing with before calling anyone.</div>
        <div class="how">ncpgambling.org &rarr;</div>
      </a>
      <a class="card" href="https://www.gamblersanonymous.org/" target="_blank" rel="noopener noreferrer">
        <div class="name">Gamblers Anonymous</div>
        <div class="what">Free 12-step fellowship for people who want to stop gambling. In-person and virtual meetings around the world, open to anyone, no cost to attend.</div>
        <div class="how">gamblersanonymous.org &rarr;</div>
      </a>
      <a class="card" href="https://www.ncpgambling.org/help-treatment/self-exclusion/" target="_blank" rel="noopener noreferrer">
        <div class="name">Self-exclusion programs</div>
        <div class="what">Formal, legally-backed programs that bar you from entering casinos or opening sportsbook accounts in your state for a set period of years, or for life. The NCPG page lists every state's program.</div>
        <div class="how">Self-exclusion directory &rarr;</div>
      </a>
      <a class="card" href="https://www.gam-anon.org/" target="_blank" rel="noopener noreferrer">
        <div class="name">Gam-Anon (for family and friends)</div>
        <div class="what">A fellowship for the people in a problem gambler's life, parallel to Gamblers Anonymous. If someone you love is in it, this is for you.</div>
        <div class="how">gam-anon.org &rarr;</div>
      </a>
    </div>

    <p class="note"><b>Outside the US?</b> The resources above are US-based. Most countries have their own national helpline and self-exclusion program. Search for "problem gambling helpline" plus your country, or ask your health provider for a local referral.</p>

    <h2><span class="num">04</span>Close your ScoutEdge account</h2>
    <p>If you want to step away from the Service entirely, email <a href="mailto:support@scoutedge.site">support@scoutedge.site</a> and we will close your account and stop any active subscription. You don't need to explain why. We will confirm back in writing when it's done.</p>

    <p class="updated">Last updated: 2026-10-04 &middot; 21+ only</p>
  </article>
</main>

<footer>
  <div class="wrap foot-row">
    <span>&copy; {{ date('Y') }} ScoutEdge. Not a sportsbook. No bets are placed here.</span>
    <div class="foot-links">
      <a href="{{ route('legal.terms') }}">Terms</a>
      <a href="{{ route('legal.privacy') }}">Privacy</a>
      <a href="{{ route('contact') }}">Contact</a>
      <a href="{{ route('responsible-gambling') }}">Responsible Gambling</a>
    </div>
  </div>
</footer>
</body>
</html>
