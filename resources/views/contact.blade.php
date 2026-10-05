<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<title>Contact &middot; ScoutEdge</title>
<meta name="description" content="Reach ScoutEdge at support@scoutedge.site. We reply within 48 hours.">
<meta name="robots" content="index, follow">
<link rel="canonical" href="{{ url('/contact') }}">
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
h1{font-size:clamp(44px,6vw,72px);font-weight:500;line-height:1;letter-spacing:-.04em;margin-bottom:28px;text-wrap:balance}
.lede{font-size:19px;line-height:1.55;color:var(--text-strong);margin-bottom:16px;text-wrap:pretty;max-width:620px}
.lede b{color:var(--text);font-weight:500}

.mail-card{margin:48px 0 56px;padding:36px 36px;border:1px solid var(--line-2);border-left:3px solid var(--green);border-radius:12px;background:linear-gradient(180deg,rgba(0,255,135,.04),rgba(0,255,135,0))}
.mail-card .lbl{font-family:var(--mono);font-size:12px;color:var(--text-mid);letter-spacing:.14em;text-transform:uppercase;margin-bottom:14px}
.mail-card a.addr{display:inline-block;font-family:var(--mono);font-size:clamp(26px,4.4vw,40px);font-weight:600;color:var(--green);letter-spacing:-.01em;line-height:1;word-break:break-word}
.mail-card a.addr:hover{color:#7CFFC0;text-decoration:none}
.mail-card .meta{margin-top:14px;font-size:14px;color:var(--text-mid)}

h2{font-size:22px;font-weight:600;letter-spacing:-.01em;margin:56px 0 18px;padding-top:36px;border-top:1px solid var(--line);color:var(--text)}
h2 .num{font-family:var(--mono);font-weight:500;font-size:12px;color:var(--text-dim);display:block;letter-spacing:.1em;margin-bottom:6px}

.topics{display:grid;grid-template-columns:160px 1fr;gap:16px 24px;margin:16px 0 20px}
.topics .k{font-family:var(--mono);font-size:13px;color:var(--text);letter-spacing:.02em;padding-top:2px}
.topics .v{color:var(--text-strong);font-size:15px;line-height:1.55}
.topics .v a{color:var(--green)}
.topics .v b{color:var(--text);font-weight:500}
@media(max-width:600px){.topics{grid-template-columns:1fr;gap:4px 0}.topics .k{padding-top:12px}.topics .k:first-child{padding-top:0}}

p{margin-bottom:16px;color:var(--text-strong)}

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
    <span class="eyebrow"><span class="d"></span>Contact</span>
    <h1>Get in touch.</h1>
    <p class="lede">One mailbox, one human on the other end. No forms, no ticket queue, no chatbot. We reply within <b>48 hours</b>, usually faster.</p>

    <div class="mail-card">
      <div class="lbl">Email us &middot; replies within 48 hours</div>
      <a href="mailto:support@scoutedge.site" class="addr">support@scoutedge.site</a>
      <div class="meta">Click the address to open your email app with a draft ready to go.</div>
    </div>

    <h2><span class="num">01</span>What to write about</h2>
    <p>Any of these, or something we didn't think of. A short, specific subject line gets a faster answer than a vague one.</p>
    <div class="topics">
      <div class="k">Billing</div>
      <div class="v">Receipts, failed charges, refund questions, canceling a subscription, changing a payment method, VAT or tax paperwork.</div>

      <div class="k">Bug reports</div>
      <div class="v">Something broken or acting strange. Please include <b>what you were doing</b>, <b>what you expected</b>, <b>what happened instead</b>, the <b>page URL</b>, and your <b>browser or device</b>. A screenshot helps.</div>

      <div class="k">Feature requests</div>
      <div class="v">What you wish ScoutEdge did. Tell us the problem you're trying to solve, not just the solution; we may already be building toward it, or we may surprise you with a better fit.</div>

      <div class="k">Account issues</div>
      <div class="v">Login trouble, password reset not arriving, email changes, closing an account, exporting your flags.</div>

      <div class="k">Privacy &amp; data</div>
      <div class="v">Access, correction, deletion, or portability requests under <a href="{{ route('legal.privacy') }}">our Privacy Policy</a>. We respond within 30 days.</div>

      <div class="k">Press &amp; media</div>
      <div class="v">Interviews, product reviews, newsletter mentions, podcast asks. Please include your publication and deadline.</div>

      <div class="k">Partnerships</div>
      <div class="v">Data providers, operators, affiliate programs, cross-promotion. We only partner with services that respect the user.</div>

      <div class="k">Something else</div>
      <div class="v">Just write. If it's about a specific flag or screen, paste the URL so we can see what you're seeing.</div>
    </div>

    <h2><span class="num">02</span>Response time</h2>
    <p>We reply to every message, usually inside <b>48 hours</b> on weekdays. Weekends and US holidays may be slower. If you haven't heard back in three business days, your email probably got eaten by a spam filter &mdash; resend it with "RESEND" in the subject and we'll dig it out.</p>

    <h2><span class="num">03</span>Not an emergency line</h2>
    <p>If you or someone you love is in a gambling crisis right now, don't wait on our inbox. Call or text <a href="tel:1-800-426-2537"><b>1-800-GAMBLER</b></a>, 24/7, free, confidential. See our <a href="{{ route('responsible-gambling') }}">Responsible Gambling</a> page for more resources.</p>

    <p class="updated">We read every message &middot; support@scoutedge.site</p>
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
