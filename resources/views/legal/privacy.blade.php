{{-- =====================================================================
     PRIVACY POLICY — ScoutEdge
     This is a TEMPLATE. Review with legal counsel before launch, and
     update to reflect any new third-party processors or data flows.
     ===================================================================== --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<title>Privacy Policy &middot; ScoutEdge</title>
<meta name="description" content="ScoutEdge Privacy Policy. What we collect, how we use it, and your rights.">
<meta name="robots" content="index, follow">
<link rel="canonical" href="{{ url('/privacy') }}">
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
li{margin-bottom:8px}
li::marker{color:var(--green)}
strong,b{color:var(--text);font-weight:600}
.note{margin:24px 0;padding:18px 22px;border-left:2px solid var(--amber);background:rgba(255,181,71,.06);font-size:14px;color:var(--text-strong);border-radius:0 6px 6px 0}
.note b{color:var(--amber)}
.updated{font-family:var(--mono);font-size:12px;color:var(--text-dim);letter-spacing:.06em;margin-top:72px;padding-top:28px;border-top:1px solid var(--line);text-transform:uppercase}

.svc{margin:16px 0 24px;padding:0;list-style:none}
.svc li{display:grid;grid-template-columns:160px 1fr;gap:16px;padding:14px 0;border-top:1px solid var(--line);align-items:baseline}
.svc li:last-child{border-bottom:1px solid var(--line)}
.svc .n{font-family:var(--mono);font-size:13px;color:var(--text);letter-spacing:.02em}
.svc .d{color:var(--text-strong);font-size:14px}
@media(max-width:600px){.svc li{grid-template-columns:1fr;gap:4px}}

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
    <span class="eyebrow"><span class="d"></span>Legal &middot; CH.02</span>
    <h1>Privacy Policy</h1>
    <p class="lede">What ScoutEdge collects, what it does with the data, and what rights you have over it. We keep it short, because we collect little.</p>
    <span class="stamp mono">First-party only &middot; No tracking cookies</span>

    <h2><span class="num">01</span>Information We Collect</h2>
    <p>We collect only what the Service needs to operate:</p>
    <ul>
      <li><b>Account information.</b> Email address, hashed password, display name, role, subscription status, and email-notification preferences.</li>
      <li><b>User Content.</b> The flags, picks, notes, and watchlist entries you create inside the Service.</li>
      <li><b>Usage data.</b> Minimal server-side logs covering IP address, timestamp, requested URL, HTTP status, user agent, and referrer. Retained for a short rolling window for security, debugging, and abuse-prevention.</li>
      <li><b>Billing information.</b> Handled by our payment processor (see below). We do <b>not</b> store full card numbers or bank credentials on our servers; we store only a processor-assigned customer identifier and the last four digits / expiry needed to display the card on your billing screen.</li>
    </ul>

    <h2><span class="num">02</span>How We Use Information</h2>
    <ul>
      <li>To create and operate your account.</li>
      <li>To display your flags, picks, record, and stats to you.</li>
      <li>To bill subscriptions, send receipts, and recover failed payments.</li>
      <li>To send transactional email (verification, password reset, billing notices) and, if you opt in, periodic digests.</li>
      <li>To diagnose errors, prevent abuse, and secure the Service.</li>
      <li>To comply with legal obligations.</li>
    </ul>
    <p>We do not sell your personal information. We do not share it for third-party advertising.</p>

    <h2><span class="num">03</span>Third-Party Services</h2>
    <p>The Service integrates with the following third parties. Each has its own privacy policy; follow the links to review them.</p>
    <ul class="svc">
      <li><span class="n">Stripe</span><span class="d">Billing processor (once wired). Receives payment-method and billing-address details necessary to process a subscription. We never receive your full card number.</span></li>
      <li><span class="n">Hostinger</span><span class="d">Hosting provider for the application and database. Processes requests and stores data on our behalf as a sub-processor.</span></li>
      <li><span class="n">Open-Meteo</span><span class="d">Public weather API. We query ballpark/stadium coordinates only; no personal data is sent.</span></li>
      <li><span class="n">ESPN / MLB Stats API / NHL Stats API</span><span class="d">Public first-party sports-data endpoints. We fetch schedules, scores, and lines. No personal data is sent.</span></li>
    </ul>
    <p>We do not use third-party analytics, advertising networks, pixel trackers, or data brokers.</p>

    <h2><span class="num">04</span>Cookies</h2>
    <p>ScoutEdge uses <b>first-party session cookies only</b>: a session identifier that keeps you logged in, and a CSRF token that protects form submissions. No tracking cookies, no third-party advertising cookies, no cross-site identifiers.</p>

    <h2><span class="num">05</span>Data Retention</h2>
    <ul>
      <li><b>Flags and User Content.</b> Kept indefinitely while your account is active, so your long-term hit-rate record stays intact. You can delete individual flags at any time, or request full-account deletion.</li>
      <li><b>Account record.</b> Kept while the account is active; deleted on request or after a reasonable period following account closure.</li>
      <li><b>Billing records.</b> Retained as required by applicable tax and accounting law (typically seven years).</li>
      <li><b>Server logs.</b> Retained on a short rolling window (typically 14 to 30 days).</li>
    </ul>

    <h2><span class="num">06</span>Your Rights</h2>
    <p>Depending on where you live, you have one or more of the following rights:</p>
    <ul>
      <li><b>Access.</b> Request a copy of the personal information we hold about you.</li>
      <li><b>Correction.</b> Correct inaccurate or incomplete information.</li>
      <li><b>Deletion.</b> Delete your account and the User Content tied to it, subject to legal retention requirements.</li>
      <li><b>Portability.</b> Receive your User Content in a machine-readable format.</li>
      <li><b>Objection.</b> Object to specific processing activities.</li>
    </ul>
    <p>To exercise any of these, email <a href="mailto:support@scoutedge.site">support@scoutedge.site</a>. We will respond within 30 days.</p>

    <h2><span class="num">07</span>Children's Privacy</h2>
    <p>ScoutEdge is <b>not intended for anyone under 21</b>. We do not knowingly collect information from minors. If you believe a minor has created an account, email <a href="mailto:support@scoutedge.site">support@scoutedge.site</a> and we will delete the account and associated data.</p>

    <h2><span class="num">08</span>Security</h2>
    <p>We hash passwords, serve all pages over TLS, scope data access by role, and keep the host and framework patched. No system is perfectly secure; we encourage strong, unique passwords and will notify affected users promptly if a breach occurs.</p>

    <h2><span class="num">09</span>International Transfers</h2>
    <p>ScoutEdge is hosted in the United States. If you access the Service from outside the US, your information is transferred to and processed in the US. By using the Service you consent to this transfer.</p>

    <h2><span class="num">10</span>Changes to this Policy</h2>
    <p>We may update this policy from time to time. The "last updated" date reflects the most recent revision. Material changes will be communicated by in-app notice or email where feasible.</p>

    <h2><span class="num">11</span>Contact</h2>
    <p>Privacy questions, access requests, or deletion requests: email <a href="mailto:support@scoutedge.site">support@scoutedge.site</a>, or use the <a href="{{ route('contact') }}">contact page</a>.</p>

    <p class="updated">Last updated: 2026-10-04</p>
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
