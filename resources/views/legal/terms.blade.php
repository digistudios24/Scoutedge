{{-- =====================================================================
     TERMS OF SERVICE — ScoutEdge
     This is a TEMPLATE. Review with legal counsel before launch, and
     specify a governing-law jurisdiction before accepting payments.
     ===================================================================== --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<title>Terms of Service · ScoutEdge</title>
<meta name="description" content="ScoutEdge Terms of Service. ScoutEdge is a personal scouting log and research tool, not a sportsbook.">
<meta name="robots" content="index, follow">
<link rel="canonical" href="{{ url('/terms') }}">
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
    <span class="eyebrow"><span class="d"></span>Legal &middot; CH.01</span>
    <h1>Terms of Service</h1>
    <p class="lede">These terms govern your use of <b>ScoutEdge</b>, a personal scouting log and research tool for sports bettors. Read them carefully. Using the service means you accept them.</p>
    <span class="stamp mono">21+ only &middot; Not a sportsbook</span>

    <h2><span class="num">01</span>Acceptance of Terms</h2>
    <p>By creating an account, logging in, or otherwise using ScoutEdge (the "Service"), you agree to be bound by these Terms of Service and our <a href="{{ route('legal.privacy') }}">Privacy Policy</a>. If you do not agree, do not use the Service. We may update these terms from time to time; your continued use after an update constitutes acceptance of the revised terms.</p>

    <h2><span class="num">02</span>Service Description</h2>
    <p>ScoutEdge is a <b>scouting log and research tool</b>. It lets a user record pre-game observations ("flags") on sporting events, maintain a personal hit-rate record, and view publicly-available sports data (schedules, lines, weather) to inform their own research.</p>
    <p class="note"><b>ScoutEdge is not a sportsbook.</b> We do not accept wagers, hold funds, settle bets, or facilitate gambling of any kind. Odds and lines shown in the Service are informational, sourced from public feeds, and may be delayed or inaccurate. Any actual wagering happens off-platform, through licensed operators chosen by the user, at the user's sole discretion and risk.</p>

    <h2><span class="num">03</span>Eligibility</h2>
    <p>You must be at least <b>21 years of age</b> and legally permitted to use sports-information and gambling-adjacent services in your jurisdiction to use ScoutEdge. By using the Service you represent and warrant that:</p>
    <ul>
      <li>You are at least 21 years old.</li>
      <li>You are not located in a jurisdiction where sports-information services, sports betting, or related tools are prohibited.</li>
      <li>You are not on any self-exclusion list, voluntary or statutory.</li>
      <li>You are using the Service for personal, non-commercial research only.</li>
    </ul>

    <h2><span class="num">04</span>User Accounts</h2>
    <p>You are responsible for maintaining the confidentiality of your account credentials and for all activity under your account. Notify us immediately at <a href="mailto:support@scoutedge.site">support@scoutedge.site</a> of any unauthorized access. One account per person. You may not share, sell, or transfer your account.</p>

    <h2><span class="num">05</span>Subscription and Billing</h2>
    <p>Paid plans are billed on a <b>monthly recurring basis</b> through a third-party payment processor (currently Stripe). By subscribing you authorize the processor to charge the payment method you provide on each billing cycle until you cancel.</p>
    <ul>
      <li><b>Cancel anytime.</b> You may cancel your subscription at any time from your account settings. Cancellation stops the next renewal.</li>
      <li><b>No refunds for partial months.</b> We do not refund partial billing periods. Access continues through the end of the paid period after cancellation.</li>
      <li><b>Price changes.</b> We may change pricing with at least 30 days' notice. If you do not accept a price change, cancel before it takes effect.</li>
      <li><b>Failed payments.</b> If a renewal payment fails, we may suspend access until payment is resolved. Repeated failures may result in account closure.</li>
      <li><b>Taxes.</b> Prices are exclusive of applicable taxes, which are added at checkout where required by law.</li>
    </ul>

    <h2><span class="num">06</span>User Content</h2>
    <p>"User Content" means the flags, notes, picks, and other information you create or upload in the Service. You retain ownership of your User Content. You grant ScoutEdge a worldwide, non-exclusive, royalty-free license to host, store, process, and display your User Content solely for the purpose of operating the Service for you.</p>
    <p>You are solely responsible for your User Content. Do not upload content you do not have the right to use, content that is defamatory, infringing, obscene, or unlawful, or content containing other people's personal information without consent.</p>

    <h2><span class="num">07</span>Intellectual Property</h2>
    <p>The Service, including its design, code, text, graphics, logos, and underlying technology, is owned by ScoutEdge and protected by copyright, trademark, and other intellectual-property laws. You receive a limited, revocable, non-transferable, non-sublicensable license to access and use the Service for its intended purpose. No other rights are granted. You may not copy, modify, distribute, reverse-engineer, scrape, or create derivative works except as expressly permitted.</p>

    <h2><span class="num">08</span>Prohibited Uses</h2>
    <p>You agree not to:</p>
    <ul>
      <li>Use the Service for any illegal purpose or in violation of any applicable law.</li>
      <li>Attempt to gain unauthorized access to any part of the Service, other accounts, or related systems.</li>
      <li>Interfere with, disrupt, or overload the Service, its servers, or its networks.</li>
      <li>Scrape, crawl, data-mine, or bulk-extract Service content by any automated means.</li>
      <li>Resell, sublicense, white-label, or redistribute the Service or any portion of it.</li>
      <li>Use the Service to facilitate match-fixing, insider wagering, or any form of integrity-compromising activity.</li>
      <li>Impersonate another person or misrepresent your affiliation with any entity.</li>
      <li>Upload malware, exploit vulnerabilities, or probe security without written authorization.</li>
    </ul>

    <h2><span class="num">09</span>Disclaimers</h2>
    <p>The Service is provided <b>"as is" and "as available"</b> without warranty of any kind, express or implied, including merchantability, fitness for a particular purpose, non-infringement, accuracy, and uninterrupted operation.</p>
    <ul>
      <li><b>No guarantee of accuracy.</b> Sports data, lines, weather, and model outputs are sourced from third parties, may be delayed, incomplete, or wrong, and may be withdrawn without notice.</li>
      <li><b>Past performance is not a guarantee of future results.</b> Hit rates, backtests, and historical records displayed in the Service describe prior outcomes and do not predict future outcomes.</li>
      <li><b>Gambling involves risk of loss.</b> ScoutEdge is not advice to bet. It is a research tool. Any wager you place off-platform is at your own risk, with money you can afford to lose. If you believe you may have a gambling problem, see our <a href="{{ route('responsible-gambling') }}">Responsible Gambling</a> page.</li>
      <li>Nothing in the Service is financial, investment, tax, or legal advice.</li>
    </ul>

    <h2><span class="num">10</span>Limitation of Liability</h2>
    <p>To the maximum extent permitted by law, in no event will ScoutEdge, its affiliates, officers, employees, or agents be liable for any indirect, incidental, special, consequential, exemplary, or punitive damages, including loss of profits, data, goodwill, or wagers, arising out of or related to your use of the Service, even if advised of the possibility of such damages.</p>
    <p>Our aggregate liability for any and all claims arising out of or related to the Service will not exceed the greater of (a) the amount you paid us in the twelve (12) months preceding the claim, or (b) one hundred US dollars ($100).</p>

    <h2><span class="num">11</span>Indemnification</h2>
    <p>You agree to defend, indemnify, and hold harmless ScoutEdge and its affiliates from and against any claims, liabilities, damages, losses, and expenses (including reasonable attorneys' fees) arising out of or in any way connected with (a) your access to or use of the Service, (b) your User Content, (c) your violation of these terms, or (d) your violation of any third-party right.</p>

    <h2><span class="num">12</span>Termination</h2>
    <p>You may terminate your account at any time from account settings or by emailing <a href="mailto:support@scoutedge.site">support@scoutedge.site</a>. We may suspend or terminate your access, with or without notice, for any violation of these terms, for suspected fraud or abuse, or for operational reasons. Sections that by their nature should survive termination (ownership, disclaimers, limitation of liability, indemnification, governing law) survive.</p>

    <h2><span class="num">13</span>Changes to the Terms</h2>
    <p>We may revise these terms from time to time. The "last updated" date at the bottom of this page reflects the most recent revision. Material changes will be communicated by in-app notice or email where feasible. Your continued use of the Service after a revision takes effect constitutes acceptance.</p>

    <h2><span class="num">14</span>Governing Law</h2>
    <p>These terms are governed by the laws of <b>[Governing jurisdiction to be determined before launch]</b>, without regard to its conflict-of-laws rules. Any dispute arising out of or related to these terms or the Service will be resolved in the state or federal courts located in that jurisdiction, and you consent to the personal jurisdiction of those courts.</p>
    <p class="note"><b>Placeholder.</b> Daniel will specify the governing jurisdiction and forum (e.g. a US state, or a specific county) before the Service begins accepting paid subscriptions.</p>

    <h2><span class="num">15</span>Contact</h2>
    <p>Questions about these terms? Email <a href="mailto:support@scoutedge.site">support@scoutedge.site</a> or visit the <a href="{{ route('contact') }}">contact page</a>.</p>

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
