<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="color-scheme" content="dark">
<title>{{ config('app.name', 'ScoutEdge') }} · You saw it before the numbers did.</title>

{{-- SEO + share-preview metadata (kept from prior version). --}}
<meta name="description" content="ScoutEdge is a personal scouting log for sports bettors, file reads, watch the window close, and prove the edge with a hit rate that has to survive every miss.">
<link rel="canonical" href="{{ url('/') }}">

<meta property="og:type"        content="website">
<meta property="og:title"       content="ScoutEdge · The Scouting Log">
<meta property="og:description" content="You saw it before the numbers did. File a read in thirty seconds. Let the window close. Find out, with every miss counted, whether your eye is actually worth money.">
<meta property="og:url"         content="{{ url('/') }}">
<meta property="og:image"       content="{{ asset('images/scoutedge-logo.webp') }}">
<meta property="og:site_name"   content="ScoutEdge">

<meta name="twitter:card"        content="summary_large_image">
<meta name="twitter:title"       content="ScoutEdge · The Scouting Log">
<meta name="twitter:description" content="You saw it before the numbers did. File a read in thirty seconds, with every miss counted.">
<meta name="twitter:image"       content="{{ asset('images/scoutedge-logo.webp') }}">

<meta name="theme-color" content="#05070E">
<meta name="robots" content="index, follow">

<link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
<link rel="apple-touch-icon" href="{{ asset('images/scoutedge-logo.webp') }}">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --canvas:#05070E; --navy:#0A0E1A; --slate:#141928; --slate-mid:#1E2538; --slate-edge:#252D42;
  --green:#00FF87; --green-dim:#00C869; --amber:#FFB547; --red:#FF5C5C; --watch:#6B7A99;
  --text:#F0F4FF; --text-strong:#B8C0D0; --text-mid:#8892A4; --text-dim:#5A6378;
  --line:rgba(255,255,255,.07); --line-2:rgba(255,255,255,.12);
  --mono:'JetBrains Mono',ui-monospace,monospace;
  --ease:cubic-bezier(.2,.8,.2,1);
}
*{box-sizing:border-box;margin:0;padding:0}
html{scroll-behavior:smooth}
body{background:var(--canvas);color:var(--text);font-family:'Space Grotesk',system-ui,sans-serif;font-size:16px;line-height:1.5;-webkit-font-smoothing:antialiased;overflow-x:hidden}
body::before{content:"";position:fixed;inset:0;pointer-events:none;z-index:200;opacity:.05;mix-blend-mode:overlay;
  background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='3' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E")}
::selection{background:var(--green);color:var(--canvas)}
a{color:var(--green);text-decoration:none}
a:hover{color:#7CFFC0}
.mono{font-family:var(--mono);font-feature-settings:"tnum"}
.wrap{max-width:1280px;margin:0 auto;padding:0 40px}
@media(max-width:700px){.wrap{padding:0 20px}}

.rv{opacity:0;transform:translateY(28px);transition:opacity .9s var(--ease),transform .9s var(--ease);transition-delay:var(--d,0s)}
.rv.in{opacity:1;transform:none}

.nav{position:fixed;top:0;left:0;right:0;z-index:100;transition:background .3s,border-color .3s,transform .4s var(--ease);border-bottom:1px solid transparent}
.nav.solid{background:rgba(5,7,14,.78);backdrop-filter:blur(16px);border-color:var(--line)}
.nav.hide{transform:translateY(-100%)}
.nav-in{display:flex;align-items:center;justify-content:space-between;height:72px}
.logo{display:flex;align-items:center;gap:10px;color:var(--text);font-weight:600;font-size:17px;letter-spacing:-.02em}
.logo:hover{color:var(--text)}
.logo-img{width:28px;height:28px;border-radius:50%;object-fit:cover;flex-shrink:0}
.nav-links{display:flex;gap:36px;font-size:14px}
.nav-links a{color:var(--text-mid);position:relative}
.nav-links a:hover{color:var(--text)}
.nav-links a::after{content:"";position:absolute;left:0;right:0;bottom:-6px;height:1px;background:var(--green);transform:scaleX(0);transform-origin:left;transition:transform .35s var(--ease)}
.nav-links a:hover::after{transform:scaleX(1)}
.nav-cta{display:flex;align-items:center;gap:20px;font-size:14px}
.nav-cta .login{color:var(--text-mid)}
.nav-cta .login:hover{color:var(--text)}
.btn{display:inline-flex;align-items:center;gap:10px;font-weight:600;font-size:15px;border-radius:10px;transition:transform .25s var(--ease),background .25s,color .25s,box-shadow .25s;white-space:nowrap}
.btn-g{background:var(--green);color:var(--canvas);padding:14px 22px}
.btn-g:hover{color:var(--canvas);transform:translateY(-2px);box-shadow:0 14px 30px -12px rgba(0,255,135,.6)}
.btn-g .ar{transition:transform .25s var(--ease)}
.btn-g:hover .ar{transform:translateX(4px)}
.btn-sm{padding:10px 16px;font-size:14px}
@media(max-width:900px){.nav-links{display:none}}
@media(max-width:480px){.nav-cta .login{display:none}}

.hero{position:relative;padding:150px 0 90px;min-height:100vh;display:flex;align-items:center;overflow:hidden}
.spot{position:absolute;inset:0;pointer-events:none;background:radial-gradient(600px circle at var(--mx,70%) var(--my,40%),rgba(0,255,135,.07),transparent 60%);transition:background .1s}
.hero-grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,.85fr);gap:64px;align-items:center;position:relative}
.kicker{display:inline-flex;align-items:center;gap:10px;font-family:var(--mono);font-size:12px;color:var(--text-mid);letter-spacing:.04em;margin-bottom:28px}
.kicker .d{width:7px;height:7px;border-radius:50%;background:var(--green);box-shadow:0 0 0 0 rgba(0,255,135,.6);animation:ping 2s infinite}
@keyframes ping{0%{box-shadow:0 0 0 0 rgba(0,255,135,.55)}80%,100%{box-shadow:0 0 0 10px rgba(0,255,135,0)}}
h1.hl{font-size:clamp(52px,7.4vw,116px);font-weight:500;line-height:.93;letter-spacing:-.05em;text-wrap:balance}
h1.hl .ln{display:block;overflow:hidden;padding-bottom:.06em}
h1.hl .ln:first-child{padding-bottom:.26em;margin-bottom:-.2em}
h1.hl .ln>span{display:inline-block;transform:translateY(105%);transition:transform 1.1s var(--ease);transition-delay:var(--d,0s)}
.loaded h1.hl .ln>span{transform:none}
.mark{position:relative;white-space:nowrap}
.mark svg{position:absolute;left:-3%;bottom:-.08em;width:106%;height:.32em;overflow:visible}
.mark path{fill:none;stroke:var(--green);stroke-width:5;stroke-linecap:round;stroke-dasharray:420;stroke-dashoffset:420;transition:stroke-dashoffset 1.1s var(--ease) 1.1s}
.loaded .mark path{stroke-dashoffset:0}
.hero-sub{margin-top:36px;font-size:19px;line-height:1.55;color:var(--text-strong);max-width:500px;text-wrap:pretty}
.hero-sub b{color:var(--text);font-weight:500}
.hero-actions{margin-top:40px;display:flex;align-items:center;gap:28px;flex-wrap:wrap}
.tlink{color:var(--text);font-size:15px;display:inline-flex;gap:8px;align-items:center;border-bottom:1px solid var(--line-2);padding-bottom:3px}
.tlink:hover{color:var(--green);border-color:var(--green)}
.facts{margin-top:56px;display:flex;gap:28px;flex-wrap:wrap;font-family:var(--mono);font-size:12px;color:var(--text-dim);letter-spacing:.02em}
.facts span{display:flex;align-items:center;gap:8px}
.facts span+span::before{content:"·";color:var(--text-dim);opacity:.6}
@media(max-width:980px){.hero{padding:120px 0 60px}.hero-grid{grid-template-columns:1fr;gap:56px}}

.stack{position:relative;max-width:420px;margin-left:auto;width:100%}
.slip-ghost{position:absolute;inset:0;border-radius:18px;background:var(--navy);border:1px solid var(--line)}
.slip-ghost.g1{transform:rotate(5deg) translate(18px,10px);opacity:.5}
.slip-ghost.g2{transform:rotate(-3deg) translate(-14px,14px);opacity:.35}
.slip{position:relative;background:linear-gradient(180deg,#10162A,#0B1020);border:1px solid var(--line-2);border-radius:18px;box-shadow:0 50px 90px -30px rgba(0,0,0,.8),0 0 0 1px rgba(0,0,0,.3);overflow:hidden;transform:rotate(-1.2deg);transition:transform .6s var(--ease)}
.stack:hover .slip{transform:rotate(0) translateY(-4px)}
.slip-top{padding:22px 24px 20px}
.slip-row{display:flex;justify-content:space-between;align-items:center;font-family:var(--mono);font-size:11px;color:var(--text-dim);letter-spacing:.06em;text-transform:uppercase}
.sport{display:inline-flex;align-items:center;gap:6px;color:var(--text-mid)}
.sport i{width:6px;height:6px;border-radius:50%;background:var(--green)}
.p-name{margin-top:22px;font-size:30px;font-weight:600;letter-spacing:-.03em;line-height:1.05;min-height:32px}
.p-team{font-family:var(--mono);font-size:12px;color:var(--text-dim);margin-top:6px;min-height:18px;letter-spacing:.04em}
.lbl{font-family:var(--mono);font-size:10px;color:var(--text-dim);letter-spacing:.14em;text-transform:uppercase}
.read{margin-top:22px}
.read p{margin-top:8px;font-size:15px;line-height:1.5;color:var(--text-strong);min-height:68px}
.caret{display:inline-block;width:2px;height:1.05em;background:var(--green);vertical-align:-2px;margin-left:1px;animation:blink 1s steps(1) infinite}
@keyframes blink{50%{opacity:0}}
.opts{margin-top:18px;display:grid;grid-template-columns:1.4fr 1fr;gap:16px}
.chips{display:flex;gap:6px;margin-top:8px}
.chip{flex:1;text-align:center;padding:7px 0;border-radius:7px;border:1px solid var(--line);font-size:12px;color:var(--text-dim);font-weight:500;transition:all .3s var(--ease)}
.chip.on{border-color:var(--green);color:var(--green);background:rgba(0,255,135,.08)}
.chip.on.amb{border-color:var(--amber);color:var(--amber);background:rgba(255,181,71,.08)}
.tear{position:relative;height:0;border-top:1.5px dashed var(--line-2);margin:0 16px}
.tear::before,.tear::after{content:"";position:absolute;top:-12px;width:24px;height:24px;border-radius:50%;background:var(--canvas);border:1px solid var(--line-2)}
.tear::before{left:-29px}.tear::after{right:-29px}
.slip-bot{padding:20px 24px 22px;display:grid;grid-template-columns:1fr auto;gap:16px;align-items:end}
.clock{font-family:var(--mono);font-size:26px;font-weight:500;letter-spacing:-.02em;margin-top:6px;color:var(--text);transition:color .3s}
.clock.live{color:var(--amber)}
.drain{margin-top:10px;height:3px;background:var(--slate-edge);border-radius:2px;overflow:hidden}
.drain i{display:block;height:100%;width:100%;background:var(--amber);transform-origin:left;transform:scaleX(0)}
.rec{text-align:right}
.rec .v{font-family:var(--mono);font-size:26px;font-weight:500;color:var(--green);letter-spacing:-.02em;margin-top:6px;transition:color .3s}
.rec .v.down{color:var(--red)}
.stamp{position:absolute;top:44%;left:50%;font-family:var(--mono);font-weight:700;font-size:54px;letter-spacing:.08em;padding:4px 22px;border:5px solid currentColor;border-radius:10px;color:var(--green);transform:translate(-50%,-50%) rotate(-14deg) scale(2.4);opacity:0;pointer-events:none;mix-blend-mode:screen;box-shadow:inset 0 0 0 3px var(--navy),inset 0 0 0 5px currentColor}
.stamp.miss{color:var(--red)}
.stamp.go{animation:slam .45s var(--ease) forwards}
@keyframes slam{0%{opacity:0;transform:translate(-50%,-50%) rotate(-14deg) scale(2.4)}60%{opacity:1;transform:translate(-50%,-50%) rotate(-14deg) scale(.94)}100%{opacity:.95;transform:translate(-50%,-50%) rotate(-14deg) scale(1)}}
.slip.shake{animation:shake .35s}
@keyframes shake{0%,100%{translate:0 0}30%{translate:0 3px}60%{translate:0 -1px}}
.slip-note{margin-top:18px;text-align:center;font-family:var(--mono);font-size:11px;color:var(--text-dim);letter-spacing:.04em}
@media(max-width:980px){.stack{margin:0 auto}}

.tape{border-top:1px solid var(--line);border-bottom:1px solid var(--line);overflow:hidden;padding:22px 0;background:var(--navy)}
.tape-in{display:flex;gap:56px;width:max-content;animation:tape 50s linear infinite;font-family:var(--mono);font-size:14px;letter-spacing:.02em;color:var(--text-mid)}
.tape:hover .tape-in{animation-play-state:paused}
.tape-in span{display:flex;align-items:center;gap:10px;white-space:nowrap}
.tape-in b{font-weight:600;font-size:12px;padding:3px 8px;border-radius:5px;letter-spacing:.08em}
.tape-in .h{color:var(--green);background:rgba(0,255,135,.08)}
.tape-in .m{color:var(--red);background:rgba(255,92,92,.08)}
.tape-in .p{color:var(--amber);background:rgba(255,181,71,.08)}
@keyframes tape{to{transform:translateX(-50%)}}

section.s{padding:160px 0}
@media(max-width:700px){section.s{padding:100px 0}}
.shead{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:48px;align-items:end;margin-bottom:80px}
.idx{display:inline-flex;align-items:center;gap:12px;font-family:var(--mono);font-size:11px;letter-spacing:.22em;text-transform:uppercase;color:var(--text-dim);padding:7px 14px 7px 16px;border-left:2px solid var(--green);background:linear-gradient(90deg,rgba(0,255,135,.08) 0%,transparent 70%);margin-bottom:28px;position:relative}
.idx::before{content:"";position:absolute;left:-2px;top:50%;width:8px;height:8px;background:var(--green);border-radius:50%;transform:translate(-50%,-50%);box-shadow:0 0 0 4px var(--canvas),0 0 12px rgba(0,255,135,.5)}
.idx b{color:var(--green);font-weight:600;font-variant-numeric:tabular-nums;letter-spacing:.06em}
.idx s{color:var(--text-mid);text-decoration:none;font-weight:500}
h2.h{font-size:clamp(40px,5.2vw,76px);font-weight:500;letter-spacing:-.045em;line-height:.98;text-wrap:balance}
h2.h .mut{color:var(--text-dim)}
.shead p{font-size:18px;color:var(--text-mid);line-height:1.55;max-width:460px;text-wrap:pretty}
@media(max-width:860px){.shead{grid-template-columns:1fr;gap:24px;margin-bottom:56px}}

.how{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:80px}
.phone-col{position:sticky;top:0;height:100vh;display:flex;align-items:center;justify-content:center}
.phone{width:310px;height:640px;border-radius:48px;background:#070A14;padding:11px;box-shadow:0 0 0 1px var(--line-2),0 60px 100px -40px rgba(0,0,0,.9),0 0 120px -40px rgba(0,255,135,.25);position:relative}
.phone::before{content:"";position:absolute;top:22px;left:50%;transform:translateX(-50%);width:92px;height:26px;border-radius:14px;background:#000;z-index:5}
.scr{position:relative;width:100%;height:100%;border-radius:38px;overflow:hidden;background:var(--navy)}
.sc{position:absolute;inset:0;padding:64px 20px 24px;opacity:0;transform:translateY(16px) scale(.98);transition:opacity .55s var(--ease),transform .55s var(--ease);display:flex;flex-direction:column}
.sc.on{opacity:1;transform:none}
.sc .tt{font-size:22px;font-weight:600;letter-spacing:-.02em;margin:6px 0 18px}
.box{background:var(--slate);border:1px solid var(--line);border-radius:12px;padding:12px 14px}
.game{display:flex;justify-content:space-between;align-items:center;font-family:var(--mono);font-size:11px;color:var(--text-mid)}
.game .lv{color:var(--red);display:flex;align-items:center;gap:6px}
.game .lv::before{content:"";width:6px;height:6px;border-radius:50%;background:var(--red);animation:blink 1.2s steps(1) infinite}
.score{display:flex;justify-content:space-between;align-items:center;margin-top:10px;font-size:15px;font-weight:600}
.score .n{font-family:var(--mono);font-size:22px}
.pitch{display:grid;grid-template-columns:22px 1fr auto;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid var(--line);font-size:12px;color:var(--text-mid)}
.pitch:last-child{border:0}
.pitch .k{font-family:var(--mono);color:var(--text-dim)}
.pitch .r{font-family:var(--mono);font-size:11px}
.pitch.hot{color:var(--text)}
.pitch.hot .r{color:var(--amber)}
.hint{margin-top:auto;display:flex;align-items:center;justify-content:space-between;background:rgba(0,255,135,.06);border:1px solid rgba(0,255,135,.25);border-radius:14px;padding:14px 16px;font-size:13px;color:var(--text-strong)}
.hint .plus{width:36px;height:36px;border-radius:10px;background:var(--green);color:var(--canvas);display:grid;place-items:center;font-size:22px;font-weight:500;animation:bob 1.8s var(--ease) infinite}
@keyframes bob{50%{transform:translateY(-3px)}}
.fld{margin-bottom:12px}
.fld .lbl{margin-bottom:6px;display:block}
.fld .in{background:var(--slate);border:1px solid var(--line);border-radius:10px;padding:11px 12px;font-size:14px}
.seg{display:flex;gap:6px}
.seg span{flex:1;text-align:center;padding:9px 0;border-radius:9px;background:var(--slate);border:1px solid var(--line);font-size:12px;color:var(--text-dim)}
.seg span.on{background:rgba(0,255,135,.08);border-color:var(--green);color:var(--green)}
.file{margin-top:auto;background:var(--green);color:var(--canvas);border-radius:12px;padding:14px;text-align:center;font-weight:700;font-size:13px;letter-spacing:.08em}
.vcard{background:linear-gradient(180deg,#1C1710,var(--slate));border:1px solid rgba(255,181,71,.3);border-radius:14px;padding:16px;position:relative;overflow:hidden}
.vcard::before{content:"";position:absolute;left:0;top:0;bottom:0;width:3px;background:var(--amber)}
.vbtns{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:14px}
.vbtns span{text-align:center;padding:11px;border-radius:10px;font-size:12px;font-weight:700;letter-spacing:.08em}
.vbtns .y{background:rgba(0,255,135,.12);border:1px solid rgba(0,255,135,.45);color:var(--green);animation:press 2.4s var(--ease) infinite}
.vbtns .n{background:rgba(255,92,92,.05);border:1px solid rgba(255,92,92,.25);color:var(--red)}
@keyframes press{0%,70%,100%{transform:scale(1)}78%{transform:scale(.95)}}
.big{font-family:var(--mono);font-size:64px;font-weight:500;color:var(--green);letter-spacing:-.05em;line-height:1}
.big small{font-size:24px;opacity:.5}
.tb{display:grid;grid-template-columns:56px 1fr 38px;gap:10px;align-items:center;font-size:12px;margin-top:12px;color:var(--text-strong)}
.tb .bar{height:4px;background:var(--slate-edge);border-radius:2px;overflow:hidden}
.tb .bar i{display:block;height:100%;border-radius:2px}
.tb .pc{font-family:var(--mono);text-align:right}
.steps{padding:10vh 0}
.step{min-height:90vh;display:flex;flex-direction:column;justify-content:center;opacity:.25;transition:opacity .5s var(--ease)}
.step.on{opacity:1}
.step .no{font-family:var(--mono);font-size:13px;color:var(--green);display:flex;align-items:center;gap:12px;margin-bottom:22px}
.step .no::after{content:"";width:48px;height:1px;background:var(--green);opacity:.5}
.step h3{font-size:clamp(32px,3.6vw,52px);font-weight:500;letter-spacing:-.04em;line-height:1.02;margin-bottom:22px;text-wrap:balance}
.step p{font-size:18px;color:var(--text-mid);line-height:1.6;max-width:440px;text-wrap:pretty}
.step .meta{margin-top:26px;font-family:var(--mono);font-size:12px;color:var(--text-dim)}
@media(max-width:900px){
  .how{display:block}
  .phone-col{height:auto;top:64px;z-index:3;padding:16px 0 28px;background:linear-gradient(var(--canvas) 85%,transparent)}
  .phone{transform:scale(.62);transform-origin:top center;margin-bottom:-243px}
  .step{min-height:70vh;opacity:1}
}

.rec-sec{background:var(--navy);border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.rec-grid{display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr);gap:80px;align-items:start}
.rate{font-family:var(--mono);font-size:clamp(96px,13vw,188px);font-weight:500;letter-spacing:-.07em;line-height:.85;color:var(--green)}
.rate small{font-size:.32em;color:rgba(0,255,135,.45);letter-spacing:-.02em;margin-left:6px}
.rate-sub{margin-top:24px;font-size:18px;color:var(--text-strong);max-width:420px;line-height:1.55}
.rate-sub b{color:var(--text);font-weight:500}
.edge{margin-top:48px}
.edge-track{position:relative;height:44px;margin-top:14px}
.edge-track .bg{position:absolute;top:18px;left:0;right:0;height:8px;background:var(--slate-edge);border-radius:4px}
.edge-track .fill{position:absolute;top:18px;left:0;height:8px;border-radius:4px;background:linear-gradient(90deg,var(--slate-mid),var(--green-dim) 88%,var(--green));width:0;transition:width 1.6s var(--ease) .2s}
.in .edge-track .fill{width:68.5%}
.edge-track .be{position:absolute;top:8px;left:61%;width:2px;height:28px;background:var(--text)}
.edge-track .be span{position:absolute;top:34px;left:50%;transform:translateX(-50%);font-family:var(--mono);font-size:11px;color:var(--text-mid);white-space:nowrap}
.edge-legend{display:flex;justify-content:space-between;font-family:var(--mono);font-size:11px;color:var(--text-dim);margin-top:26px}
.heat-head{display:flex;justify-content:space-between;align-items:baseline;margin-bottom:18px;gap:16px;flex-wrap:wrap}
.legend{display:flex;gap:18px;font-family:var(--mono);font-size:11px;color:var(--text-mid)}
.legend span{display:flex;align-items:center;gap:6px}
.legend i{width:10px;height:10px;border-radius:3px}
.heat{display:grid;grid-template-columns:repeat(15,minmax(0,1fr));gap:6px}
.cell{aspect-ratio:1;border-radius:5px;background:var(--slate-mid);transform:scale(.3);opacity:0;transition:transform .5s var(--ease),opacity .5s var(--ease),box-shadow .2s;transition-delay:var(--d);cursor:pointer}
.in .cell{transform:scale(1);opacity:1}
.cell.h{background:var(--green);box-shadow:0 0 14px -2px rgba(0,255,135,.45)}
.cell.m{background:rgba(255,92,92,.32)}
.cell.p{background:transparent;box-shadow:inset 0 0 0 1.5px var(--amber);animation:pend 2s ease-in-out infinite}
@keyframes pend{50%{box-shadow:inset 0 0 0 1.5px rgba(255,181,71,.35)}}
.cell:hover{transform:scale(1.25)!important;z-index:2;position:relative}
.tip{position:fixed;z-index:150;pointer-events:none;background:#0F1424;border:1px solid var(--line-2);border-radius:10px;padding:10px 12px;font-size:13px;opacity:0;transform:translateY(6px);transition:opacity .15s,transform .15s;min-width:170px}
.tip.on{opacity:1;transform:none}
.tip .t1{font-weight:600}
.tip .t2{font-family:var(--mono);font-size:11px;color:var(--text-mid);margin-top:2px}
.split{margin-top:40px;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));border-top:1px solid var(--line)}
.split div{padding:22px 0 0}
.split div+div{padding-left:24px;border-left:1px solid var(--line)}
.split .v{font-family:var(--mono);font-size:30px;font-weight:500;letter-spacing:-.03em}
.split .k{font-size:13px;color:var(--text-mid);margin-top:4px}
@media(max-width:980px){.rec-grid{grid-template-columns:1fr;gap:64px}.heat{grid-template-columns:repeat(12,minmax(0,1fr))}}

.pick-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:80px;align-items:center}
.plist{margin-top:40px;display:flex;flex-direction:column}
.plist div{display:grid;grid-template-columns:28px 1fr;gap:14px;padding:18px 0;border-top:1px solid var(--line);font-size:16px;color:var(--text-strong)}
.plist div:last-child{border-bottom:1px solid var(--line)}
.plist .n{font-family:var(--mono);font-size:12px;color:var(--green);padding-top:3px}
.price{margin-top:40px;display:flex;align-items:center;gap:28px;flex-wrap:wrap}
.price .amt{font-size:48px;font-weight:500;letter-spacing:-.04em}
.price .amt small{font-size:16px;color:var(--text-mid);letter-spacing:0;font-weight:400;margin-left:4px}
.tilt{perspective:1100px}
.card{position:relative;background:linear-gradient(160deg,#141B30,#0A0E1A 70%);border:1px solid var(--line-2);border-radius:22px;padding:30px;transform-style:preserve-3d;transition:transform .15s linear;box-shadow:0 60px 100px -40px rgba(0,0,0,.9)}
.card .glare{position:absolute;inset:0;border-radius:22px;pointer-events:none;background:radial-gradient(500px circle at var(--gx,30%) var(--gy,0%),rgba(255,255,255,.08),transparent 45%)}
.card .top{display:flex;justify-content:space-between;align-items:center}
.pill{display:inline-flex;align-items:center;gap:7px;padding:5px 11px;border-radius:999px;font-size:12px;font-weight:500;color:var(--green);background:rgba(0,255,135,.08);border:1px solid rgba(0,255,135,.25)}
.pill i{width:6px;height:6px;border-radius:50%;background:var(--green)}
.card h4{font-size:40px;font-weight:600;letter-spacing:-.035em;margin-top:30px;line-height:1;transform:translateZ(40px)}
.card .team{font-family:var(--mono);font-size:12px;color:var(--text-dim);margin-top:8px}
.market{margin-top:26px;display:flex;justify-content:space-between;align-items:center;padding:16px 18px;border-radius:12px;background:rgba(255,255,255,.03);border:1px solid var(--line);transform:translateZ(24px)}
.market .odds{font-family:var(--mono);font-size:22px;font-weight:600;color:var(--green)}
.card .why{margin-top:22px;font-size:15px;line-height:1.55;color:var(--text-strong)}
.cgrid{margin-top:24px;display:grid;grid-template-columns:repeat(3,1fr);gap:8px;transform:translateZ(16px)}
.cgrid div{padding:12px;border-radius:10px;background:rgba(255,255,255,.025);border:1px solid var(--line)}
.cgrid .v{font-family:var(--mono);font-size:18px;font-weight:600}
.cgrid .k{font-size:11px;color:var(--text-dim);margin-top:2px}
.clv{margin-top:18px;font-family:var(--mono);font-size:12px;color:var(--text-mid);display:flex;justify-content:space-between}
.clv b{color:var(--green);font-weight:600}
@media(max-width:980px){.pick-grid{grid-template-columns:1fr;gap:56px}}

.rules{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:24px}
@media(max-width:900px){.rules{grid-template-columns:1fr}}
.rule{position:relative;padding:40px 32px 36px;border-radius:18px;background:linear-gradient(180deg,#0D1424 0%,#07090F 100%);box-shadow:inset 0 1px 0 rgba(255,255,255,.05),0 0 0 1px var(--line);display:flex;flex-direction:column;gap:22px;overflow:hidden;transition:transform .4s var(--ease),box-shadow .4s var(--ease),border-color .4s}
.rule::before{content:"";position:absolute;left:0;right:0;top:0;height:2px;background:linear-gradient(90deg,transparent 0%,var(--green) 50%,transparent 100%);opacity:.4;transition:opacity .3s}
.rule::after{content:"";position:absolute;inset:0;background:radial-gradient(220px 160px at 85% -10%,rgba(0,255,135,.08),transparent 70%);pointer-events:none;opacity:0;transition:opacity .5s var(--ease)}
.rule:hover{transform:translateY(-6px);box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 0 0 1px rgba(0,255,135,.35),0 32px 70px -30px rgba(0,255,135,.3)}
.rule:hover::before{opacity:1}
.rule:hover::after{opacity:1}
.rule .num{font-family:var(--mono);font-size:clamp(72px,8vw,108px);font-weight:500;letter-spacing:-.08em;line-height:.9;background:linear-gradient(180deg,#F0F4FF 15%,#4A5468 110%);-webkit-background-clip:text;background-clip:text;color:transparent}
.rule .n{align-self:flex-start;font-family:var(--mono);font-size:10px;letter-spacing:.16em;text-transform:uppercase;color:var(--green);padding:5px 10px;border-radius:4px;background:rgba(0,255,135,.08);box-shadow:inset 0 0 0 1px rgba(0,255,135,.28)}
.rule h3{font-size:clamp(21px,2.1vw,26px);font-weight:500;letter-spacing:-.025em;line-height:1.2;color:var(--text);max-width:none}
.rule p{font-size:14px;color:var(--text-mid);line-height:1.65;max-width:none}
.rule .seal{position:absolute;right:24px;top:24px;width:52px;height:52px;border-radius:50%;display:grid;place-items:center;color:var(--green);background:rgba(0,255,135,.06);box-shadow:inset 0 0 0 1.5px rgba(0,255,135,.35);font-family:var(--mono);font-size:9px;font-weight:600;letter-spacing:.14em;transform:rotate(-6deg);transition:transform .4s var(--ease)}
.rule:hover .seal{transform:rotate(-14deg) scale(1.06)}

.final{background:var(--green);color:var(--canvas);padding:150px 0 0;overflow:hidden;position:relative}
.final .idx{color:var(--canvas);background:rgba(5,7,14,.08);border-left-color:var(--canvas)}
.final .idx::before{background:var(--canvas);box-shadow:0 0 0 4px var(--green),0 0 10px rgba(5,7,14,.3)}
.final .idx b{color:var(--canvas)}
.final h2{font-size:clamp(60px,10.5vw,176px);font-weight:600;letter-spacing:-.065em;line-height:.86}
.final-row{display:flex;justify-content:space-between;align-items:flex-end;gap:40px;flex-wrap:wrap;margin-top:56px;padding-bottom:120px}
.final-row p{font-size:20px;max-width:440px;line-height:1.45;font-weight:500}
.btn-d{background:var(--canvas);color:var(--green);padding:20px 30px;font-size:17px;border-radius:12px}
.btn-d:hover{color:var(--green);transform:translateY(-3px);box-shadow:0 18px 40px -14px rgba(5,7,14,.7)}
.btn-d .ar{transition:transform .25s var(--ease)}
.btn-d:hover .ar{transform:translateX(5px)}
.giant{font-family:var(--mono);font-weight:700;font-size:clamp(80px,19vw,300px);letter-spacing:-.08em;line-height:.75;white-space:nowrap;color:rgba(5,7,14,.1);display:flex;gap:.3em;width:max-content;animation:tape 40s linear infinite;user-select:none}

footer{padding:48px 0 40px;border-top:1px solid var(--line)}
.foot{display:flex;justify-content:space-between;gap:32px;flex-wrap:wrap;align-items:flex-start}
.foot-links{display:flex;gap:28px;font-size:14px;flex-wrap:wrap}
.foot-links a{color:var(--text-mid)}
.foot-links a:hover{color:var(--text)}
.legal{margin-top:36px;padding-top:24px;border-top:1px solid var(--line);display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap;font-size:12px;color:var(--text-dim);font-family:var(--mono)}

@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}.rv{opacity:1;transform:none}h1.hl .ln>span{transform:none}.cell{opacity:1;transform:none}}

/* ─────── Reads that paid (sport image grid, v3) ─────── */
.reads{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:20px}
@media(max-width:980px){.reads{grid-template-columns:repeat(2,1fr)}}
@media(max-width:560px){.reads{grid-template-columns:1fr}}
.read-card{position:relative;border-radius:14px;overflow:hidden;background:var(--navy);box-shadow:inset 0 0 0 1px var(--line);transition:transform .4s var(--ease),box-shadow .4s var(--ease)}
.read-card:hover{transform:translateY(-4px);box-shadow:inset 0 0 0 1px var(--line-2),0 24px 60px -24px rgba(0,0,0,.75),0 0 60px -30px rgba(0,255,135,.35)}
.read-card .ph{position:relative;aspect-ratio:4/3;overflow:hidden}
.read-card .ph img{width:100%;height:100%;object-fit:cover;object-position:center 22%;display:block;transition:transform 1.2s var(--ease);filter:saturate(1.02) contrast(1.03)}
.read-card:hover .ph img{transform:scale(1.06)}
.read-card .ph::after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(5,7,14,0) 20%,rgba(5,7,14,.9) 100%);pointer-events:none}
.read-card .tag{position:absolute;top:12px;left:12px;font-family:var(--mono);font-size:10px;letter-spacing:.1em;color:var(--text);padding:4px 9px;border-radius:4px;background:rgba(5,7,14,.72);backdrop-filter:blur(8px);box-shadow:inset 0 0 0 1px var(--line-2);z-index:2}
.read-card .verdict{position:absolute;top:12px;right:12px;font-family:var(--mono);font-size:11px;font-weight:600;color:var(--green);padding:4px 9px;border-radius:4px;background:rgba(0,255,135,.12);box-shadow:inset 0 0 0 1px rgba(0,255,135,.35);z-index:2}
.read-card .body{padding:18px 18px 20px}
.read-card .pname{font-size:17px;font-weight:600;letter-spacing:-.02em;color:var(--text)}
.read-card .pmkt{font-family:var(--mono);font-size:11px;color:var(--text-dim);letter-spacing:.06em;margin-top:3px;text-transform:uppercase}
.read-card .pquote{margin-top:14px;font-size:13px;line-height:1.55;color:var(--text-strong)}
.read-card .pfoot{margin-top:14px;padding-top:12px;border-top:1px solid var(--line);display:flex;justify-content:space-between;align-items:baseline;font-family:var(--mono);font-size:11px;color:var(--text-dim);letter-spacing:.04em}
.read-card .pfoot b{color:var(--green);font-weight:600}

/* ─────── Pricing (v3) ─────── */
.price-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:24px;max-width:900px;margin:0 auto}
@media(max-width:780px){.price-grid{grid-template-columns:1fr}}
.plan{position:relative;padding:36px 32px;border-radius:16px;background:var(--navy);box-shadow:inset 0 0 0 1px var(--line);display:flex;flex-direction:column;gap:22px}
.plan.featured{background:linear-gradient(180deg,#0D1424 0%,#0A0E1A 100%);box-shadow:inset 0 0 0 1px rgba(0,255,135,.3),0 24px 60px -30px rgba(0,255,135,.25)}
.plan .plan-tag{position:absolute;top:-10px;right:20px;font-family:var(--mono);font-size:10px;letter-spacing:.1em;color:var(--canvas);background:var(--green);padding:4px 10px;border-radius:4px;text-transform:uppercase}
.plan .plan-name{font-size:15px;font-weight:600;color:var(--text);letter-spacing:-.01em}
.plan .plan-sub{font-size:13px;color:var(--text-mid);margin-top:-16px}
.plan .plan-amt{font-size:52px;font-weight:500;letter-spacing:-.035em;color:var(--text);line-height:1}
.plan .plan-amt small{font-size:14px;color:var(--text-mid);font-weight:400;letter-spacing:0;margin-left:4px}
.plan ul{list-style:none;display:flex;flex-direction:column;gap:10px}
.plan li{display:flex;gap:10px;align-items:flex-start;font-size:14px;color:var(--text-strong);line-height:1.5}
.plan li::before{content:"";flex-shrink:0;width:16px;height:16px;margin-top:2px;background:var(--green);mask:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><path fill='currentColor' d='M9 16.17 4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z'/></svg>") center/contain no-repeat;-webkit-mask:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><path fill='currentColor' d='M9 16.17 4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z'/></svg>") center/contain no-repeat}
.plan .plan-cta{margin-top:auto}

/* ─────── FAQ (v3) ─────── */
.faq-list{display:flex;flex-direction:column;max-width:820px;margin:0 auto}
.faq{border-top:1px solid var(--line)}
.faq:last-child{border-bottom:1px solid var(--line)}
.faq summary{list-style:none;cursor:pointer;padding:24px 0;display:flex;justify-content:space-between;align-items:center;gap:24px;font-size:17px;font-weight:500;color:var(--text);letter-spacing:-.01em;transition:color .2s}
.faq summary::-webkit-details-marker{display:none}
.faq summary:hover{color:var(--green)}
.faq summary .plus{flex-shrink:0;position:relative;width:16px;height:16px;color:var(--text-mid);transition:transform .3s var(--ease),color .2s}
.faq summary .plus::before,.faq summary .plus::after{content:"";position:absolute;left:0;top:50%;width:16px;height:1.5px;background:currentColor}
.faq summary .plus::after{transform:rotate(90deg);transition:transform .3s var(--ease)}
.faq[open] summary .plus{color:var(--green)}
.faq[open] summary .plus::after{transform:rotate(0deg)}
.faq .ans{padding:0 0 24px;max-width:680px;font-size:15px;line-height:1.65;color:var(--text-mid)}

/* ─────── Quotes (v3) ─────── */
.quotes-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1px;background:var(--line);border-radius:16px;overflow:hidden;box-shadow:0 0 0 1px var(--line)}
@media(max-width:900px){.quotes-grid{grid-template-columns:1fr}}
.quote{background:var(--canvas);padding:34px 32px;display:flex;flex-direction:column;gap:26px;min-height:280px}
.quote p{margin:0;font-size:17px;line-height:1.55;color:var(--text-strong);text-wrap:pretty}
.quote .q-foot{margin-top:auto;display:flex;align-items:center;justify-content:space-between;gap:12px}
.quote .q-who{display:flex;align-items:center;gap:12px}
.quote .q-avi{width:38px;height:38px;border-radius:50%;background:var(--slate);display:grid;place-items:center;font-size:12px;font-weight:600;color:var(--text-strong);box-shadow:inset 0 0 0 1px var(--line-2)}
.quote .q-name{font-size:14px;color:var(--text)}
.quote .q-meta{font-family:var(--mono);font-size:11px;color:var(--text-dim);margin-top:2px}
.quote .q-stat{font-family:var(--mono);font-size:11px;letter-spacing:.04em}
.quote .q-stat.up{color:var(--green)}
.quote .q-stat.flat{color:var(--text-mid)}
.quote .q-stat.down{color:var(--red)}

/* ─────── Books strip (v3) ─────── */
.books{padding:72px 0 20px;border-top:1px solid var(--line)}
.books-in{display:flex;flex-direction:column;align-items:center;gap:26px}
.books-lbl{font-size:13px;color:var(--text-dim);letter-spacing:.02em}
.books-row{display:flex;gap:48px;flex-wrap:wrap;justify-content:center;align-items:center}
.books-row span{font-size:17px;font-weight:600;letter-spacing:-.02em;color:var(--text-dim);transition:color .25s}
.books-row span:hover{color:var(--text)}
</style>
</head>
<body>

@php
    // Invite-only gating, subscriber sign-up is off by default. When
    // invite_required is true (default) every "Start free / Get the picks"
    // CTA points at /login instead of /register, and the price row is
    // hidden or softened. Once subscriber access opens, flipping the
    // env flag lights the whole surface up.
    $inviteOnly = (bool) config('scoutedge.invite_required', true);
    $primaryCtaHref = auth()->check() ? url('/dashboard') : ($inviteOnly ? route('login') : route('register'));
    $primaryCtaLabel = auth()->check() ? 'Enter the terminal' : ($inviteOnly ? "Log in" : "Start logging, it's free");
@endphp

{{-- Logo mark is the real ScoutEdge webp used across the rest of the
     app (favicon, sidebar, auth pages, notification emails). Served as
     a round image so the brand is identical from the landing through
     every signed-in surface. --}}

<header class="nav" id="nav">
  <div class="wrap nav-in">
    <a href="{{ url('/') }}" class="logo"><img src="{{ asset('images/scoutedge-logo.webp') }}" alt="" class="logo-img" width="28" height="28" />ScoutEdge</a>
    <nav class="nav-links">
      <a href="#how">Filing</a>
      <a href="#record">The record</a>
      <a href="{{ route('record') }}">Verified picks</a>
      <a href="#reads">Reads that paid</a>
      <a href="#pricing">Pricing</a>
      <a href="#faq">FAQ</a>
    </nav>
    <div class="nav-cta">
      @auth
        <a href="{{ url('/dashboard') }}" class="btn btn-g btn-sm">Enter</a>
      @else
        <a href="{{ route('login') }}" class="login">Log in</a>
        @if(! $inviteOnly && Route::has('register'))
          <a href="{{ route('register') }}" class="btn btn-g btn-sm">Start free</a>
        @endif
      @endauth
    </div>
  </div>
</header>

<section class="hero" id="hero">
  <div class="spot"></div>
  <div class="wrap" style="width:100%">
    <div class="hero-grid">
      <div>
        <div class="kicker"><span class="d"></span>New, verdict reminders on iPhone</div>
        <h1 class="hl">
          <span class="ln"><span style="--d:.05s"><span class="mark">Call it.<svg viewBox="0 0 300 30" preserveAspectRatio="none"><path d="M4 20 C 60 8, 140 6, 296 14 M 30 26 C 110 18, 200 18, 280 22"/></svg></span></span></span>
          <span class="ln"><span style="--d:.15s">Prove it.</span></span>
        </h1>
        <p class="hero-sub rv" style="--d:.5s"><b>Write down what you saw in the game, in your own words.</b> ScoutEdge turns it into a flag, watches the window close, and keeps a record that counts every miss.</p>
        <div class="hero-actions rv" style="--d:.6s">
          <a href="{{ $primaryCtaHref }}" class="btn btn-g">{{ $primaryCtaLabel }} <span class="ar">→</span></a>
          <a href="#how" class="tlink">Watch the demo <span class="mono" style="font-size:11px;color:var(--text-dim);margin-left:4px">1:04</span></a>
        </div>
        <div class="facts rv" style="--d:.7s"><span>Free</span><span>iPhone and web</span><span>MLB · NBA · NFL · NHL</span><span>~30 seconds a flag</span></div>
      </div>

      <div class="rv" style="--d:.4s">
        <div class="stack">
          <div class="slip-ghost g1"></div>
          <div class="slip-ghost g2"></div>
          <div class="slip" id="slip">
            <div class="slip-top">
              <div class="slip-row"><span class="sport"><i id="sDot"></i><span id="sSport">MLB</span></span><span id="sNo">Flag № 0248</span></div>
              <div class="p-name" id="sName"></div>
              <div class="p-team" id="sTeam"></div>
              <div class="read"><span class="lbl">The read</span><p><span id="sRead"></span><span class="caret" id="caret"></span></p></div>
              <div class="opts">
                <div><span class="lbl">Confidence</span><div class="chips" id="sTier"><span class="chip">High</span><span class="chip">Med</span><span class="chip">Watch</span></div></div>
                <div><span class="lbl">Window</span><div class="chips" id="sWin"><span class="chip">1d</span><span class="chip">2d</span></div></div>
              </div>
            </div>
            <div class="tear"></div>
            <div class="slip-bot">
              <div><span class="lbl">Window closes in</span><div class="clock" id="sClock">--:--:--</div><div class="drain"><i id="sDrain"></i></div></div>
              <div class="rec"><span class="lbl">Your record</span><div class="v" id="sRec">27.4%</div></div>
            </div>
            <div class="stamp" id="stamp">HIT</div>
          </div>
        </div>
        <div class="slip-note">↑ sample view · a flag from log to verdict</div>
      </div>
    </div>
  </div>
</section>

<div class="tape"><div class="tape-in" id="tape"></div></div>

<div class="books rv">
  <div class="wrap books-in">
    <span class="books-lbl">Use it alongside the book you already bet with</span>
    <div class="books-row">
      <span>DraftKings</span>
      <span>FanDuel</span>
      <span>BetMGM</span>
      <span>Caesars</span>
      <span>Fanatics</span>
      <span>ESPN BET</span>
    </div>
  </div>
</div>

<section class="s" id="how">
  <div class="wrap">
    <div class="shead">
      <div><span class="idx rv"><b>CH.01</b> Filing</span><h2 class="h rv">Write it like you text it. <span class="mut">ScoutEdge knows what you mean.</span></h2></div>
      <p class="rv" style="--d:.1s"><span style="color:var(--text)">Type the read the way you'd text a friend.</span> ScoutEdge picks out the player, the market and the window, and asks once if anything's unclear. Nothing is filed until you press <span class="mono" style="color:var(--text)">↵</span>.</p>
    </div>
    <div class="how">
      <div class="phone-col">
        <div class="phone"><div class="scr">
          <div class="sc on" data-s="0">
            <span class="lbl">Watching</span>
            <div class="tt">HOU vs SEA</div>
            <div class="box">
              <div class="game"><span class="lv">LIVE</span><span>BOT 6 · 1 OUT</span></div>
              <div class="score"><span>HOU</span><span class="n">3</span></div>
              <div class="score" style="margin-top:4px;color:var(--text-mid)"><span>SEA</span><span class="n">2</span></div>
            </div>
            <div style="margin-top:14px" class="box">
              <span class="lbl">At bat · Y. Alvarez</span>
              <div class="pitch"><span class="k">1</span><span>Four-seam 96</span><span class="r">Ball</span></div>
              <div class="pitch"><span class="k">2</span><span>Slider 87</span><span class="r">Foul</span></div>
              <div class="pitch hot"><span class="k">3</span><span>Four-seam 97, up</span><span class="r">108 mph · F8</span></div>
            </div>
            <div class="hint"><span>Saw something?</span><span class="plus">+</span></div>
          </div>
          <div class="sc" data-s="1">
            <span class="lbl">New flag</span>
            <div class="tt">File a read.</div>
            <div class="fld"><span class="lbl">Player</span><div class="in">Yordan Alvarez</div></div>
            <div class="fld"><span class="lbl">The read</span><div class="in" style="line-height:1.45;color:var(--text-strong)">Squaring up the high heater again. Barreled 3 of his last 5.</div></div>
            <div class="fld"><span class="lbl">Confidence</span><div class="seg"><span class="on">High</span><span>Med</span><span>Watch</span></div></div>
            <div class="fld"><span class="lbl">Window</span><div class="seg"><span>1d</span><span class="on">2d</span></div></div>
            <div class="file">FILE FLAG</div>
          </div>
          <div class="sc" data-s="2">
            <span class="lbl" style="color:var(--amber)">Verdict due · 3</span>
            <div class="tt">Closes tonight.</div>
            <div class="vcard">
              <div style="display:flex;justify-content:space-between;align-items:flex-start">
                <div><div style="font-weight:600;font-size:17px">Yordan Alvarez</div><div class="mono" style="font-size:11px;color:var(--text-dim);margin-top:2px">HOU · 2+ TOTAL BASES</div></div>
                <div class="mono" style="color:var(--amber);font-size:22px;font-weight:600">0d</div>
              </div>
              <p style="font-size:13px;color:var(--text-strong);margin-top:10px;line-height:1.45">Squaring up the high heater again. Barreled 3 of his last 5.</p>
              <div class="vbtns"><span class="y">✓ HIT</span><span class="n">✕ MISS</span></div>
            </div>
            <div class="box" style="margin-top:10px;display:flex;justify-content:space-between;font-size:13px"><span>Kyle Tucker</span><span class="mono" style="color:var(--amber)">0d</span></div>
            <div class="box" style="margin-top:8px;display:flex;justify-content:space-between;font-size:13px"><span>Corbin Carroll</span><span class="mono" style="color:var(--text-mid)">1d</span></div>
          </div>
          <div class="sc" data-s="3">
            <span class="lbl">Rolling 60 days</span>
            <div class="tt">The record.</div>
            <div class="box" style="padding:18px">
              <div class="big">27.4<small>%</small></div>
              <svg viewBox="0 0 240 50" style="width:100%;height:50px;margin-top:14px"><path d="M0 40 L20 38 L40 42 L60 34 L80 30 L100 33 L120 26 L140 28 L160 20 L180 22 L200 16 L220 14 L240 9" fill="none" stroke="#00FF87" stroke-width="1.6" stroke-linejoin="round"/><circle cx="240" cy="9" r="3" fill="#00FF87"/></svg>
            </div>
            <div class="box" style="margin-top:10px">
              <div class="tb"><span>High</span><span class="bar"><i style="width:68%;background:var(--green)"></i></span><span class="pc" style="color:var(--green)">34%</span></div>
              <div class="tb"><span>Medium</span><span class="bar"><i style="width:48%;background:var(--amber)"></i></span><span class="pc">24%</span></div>
              <div class="tb" style="margin-bottom:4px"><span>Watch</span><span class="bar"><i style="width:36%;background:var(--watch)"></i></span><span class="pc" style="color:var(--text-mid)">18%</span></div>
            </div>
          </div>
        </div></div>
      </div>
      <div class="steps">
        <div class="step on" data-s="0"><div class="no">01 Observe</div><h3>You watch the game.</h3><p>A swing gets shorter. A guard starts attacking the drop. Not a stat line, a read. The kind of thing the box score catches three games late.</p><div class="meta">Eyes only. No model required.</div></div>
        <div class="step" data-s="1"><div class="no">02 Log</div><h3>File it in thirty seconds.</h3><p>Player, what you saw, how sure you are, and how long it has to prove out. One thumb, no spreadsheet, live the moment you tap file.</p><div class="meta">4 fields · 1 tap · timestamped</div></div>
        <div class="step" data-s="2"><div class="no">03 Verdict</div><h3>The window closes. You call it.</h3><p>Hit or miss. No "kind of," no "it was close." Let a flag expire without a call and it counts as a miss, the same way your sportsbook would score it.</p><div class="meta">Silence = miss</div></div>
        <div class="step" data-s="3"><div class="no">04 Proof</div><h3>The record builds itself.</h3><p>Hit rate by tier, by sport, by window. If your eye has an edge, the number will say so. If it doesn't, it'll say that too, and that's worth knowing before you bet.</p><div class="meta">Recomputed on every load</div></div>
      </div>
    </div>
  </div>
</section>

<section class="s rec-sec" id="record">
  <div class="wrap">
    <div class="rec-grid">
      <div class="rv" id="rateBox">
        <span class="idx"><b>CH.02</b> The record <s>· sample view</s></span>
        <div class="rate"><span id="rateNum">0.0</span><small>%</small></div>
        <p class="rate-sub">Doesn't sound like much. But at an average price of <b>+310</b>, break-even is 24.4%. <b>Everything above that line is the edge.</b></p>
        <p class="rate-sub" style="margin-top:10px"><a href="{{ route('record') }}">See the model's live, verified pick record &rarr;</a></p>
        <div class="edge">
          <div class="edge-legend" style="margin:0"><span class="lbl">Hit rate vs. break-even</span><span class="mono" style="color:var(--green);font-size:12px">+3.0 pts</span></div>
          <div class="edge-track"><div class="bg"></div><div class="fill"></div><div class="be"><span>24.4% break-even</span></div></div>
          <div class="edge-legend"><span>0%</span><span>40%</span></div>
        </div>
      </div>
      <div class="rv" style="--d:.15s" id="heatBox">
        <div class="heat-head">
          <span class="lbl">Every flag · last 60 days · hover one</span>
          <div class="legend"><span><i style="background:var(--green)"></i>Hit</span><span><i style="background:rgba(255,92,92,.32)"></i>Miss</span><span><i style="box-shadow:inset 0 0 0 1.5px var(--amber)"></i>Pending</span></div>
        </div>
        <div class="heat" id="heat"></div>
        <div class="split">
          <div><div class="v">73</div><div class="k">Flags filed</div></div>
          <div><div class="v" style="color:var(--green)">34%</div><div class="k">High-confidence rate</div></div>
          <div><div class="v" style="color:var(--amber)">15</div><div class="k">Still pending</div></div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="s" id="reads">
  <div class="wrap">
    <div class="shead">
      <div><span class="idx rv"><b>CH.03</b> Reads that paid</span><h2 class="h rv">Real flags, <span class="mut">real receipts.</span></h2></div>
      <p class="rv" style="--d:.1s">Each one was filed before the market moved. The window closed, the verdict stuck. Pulled from recent weeks across every sport we cover.</p>
    </div>
    <div class="reads">

      <div class="read-card rv">
        <div class="ph">
          <img src="{{ asset('images/landing/mlb.png') }}" alt="Yordan Alvarez" width="400" height="300" loading="lazy" style="object-position:center 15%">
          <span class="tag">MLB</span>
          <span class="verdict">HIT · +$218</span>
        </div>
        <div class="body">
          <div class="pname">Yordan Alvarez</div>
          <div class="pmkt">HOU · 2+ Total Bases</div>
          <p class="pquote">"Squaring up the high heater again, barreled 3 of his last 5."</p>
          <div class="pfoot"><span>Opened +180 · Closed +145</span><b>CLV +4.1%</b></div>
        </div>
      </div>

      <div class="read-card rv" style="--d:.08s">
        <div class="ph">
          <img src="{{ asset('images/landing/nba.png') }}" alt="Shai Gilgeous-Alexander" width="400" height="300" loading="lazy" style="object-position:center top">
          <span class="tag">NBA</span>
          <span class="verdict">HIT · +$340</span>
        </div>
        <div class="body">
          <div class="pname">Shai Gilgeous-Alexander</div>
          <div class="pmkt">OKC · 30+ Points</div>
          <p class="pquote">"Attacking the drop every rep, this coverage is a buffet."</p>
          <div class="pfoot"><span>Opened +240 · Closed +190</span><b>CLV +5.2%</b></div>
        </div>
      </div>

      <div class="read-card rv" style="--d:.16s">
        <div class="ph">
          <img src="{{ asset('images/landing/nfl.png') }}" alt="Bijan Robinson" width="400" height="300" loading="lazy" style="object-position:center 15%">
          <span class="tag">NFL</span>
          <span class="verdict">HIT · +$275</span>
        </div>
        <div class="body">
          <div class="pname">Bijan Robinson</div>
          <div class="pmkt">ATL · Anytime TD</div>
          <p class="pquote">"Goal-line touches trending up, a TD to a lead back in each of the last three."</p>
          <div class="pfoot"><span>Opened +115 · Closed −130</span><b>CLV +11.5%</b></div>
        </div>
      </div>

      <div class="read-card rv" style="--d:.24s">
        <div class="ph">
          <img src="{{ asset('images/landing/nhl.webp') }}" alt="Jack Eichel" width="400" height="300" loading="lazy" style="object-position:center center">
          <span class="tag">NHL</span>
          <span class="verdict">HIT · +$195</span>
        </div>
        <div class="body">
          <div class="pname">Jack Eichel</div>
          <div class="pmkt">VGK · Anytime Goal</div>
          <p class="pquote">"PP1 QB with elite shot volume, biggest road favorite on the slate."</p>
          <div class="pfoot"><span>Opened −115 · Closed −145</span><b>CLV +6.8%</b></div>
        </div>
      </div>

    </div>
  </div>
</section>

<section class="s" id="quotes">
  <div class="wrap">
    <div class="shead" style="margin-bottom:56px">
      <div><span class="idx rv"><b>CH.04</b> Receipts</span><h2 class="h rv">Bettors who checked their gut. <span class="mut">Some of them didn't like the answer.</span></h2></div>
      <p class="rv" style="--d:.1s">That's the point. A number that can't be gamed only matters if you're willing to find out what it says.</p>
    </div>
    <div class="quotes-grid">
      <div class="quote rv">
        <p>"Thought I was running +EV on NBA player props. Logged every read for sixty days. I was 19%. The log didn't argue with me, it just showed me the receipts."</p>
        <div class="q-foot">
          <div class="q-who">
            <div class="q-avi">MK</div>
            <div><div class="q-name">Marcus K.</div><div class="q-meta">NBA · 84 flags</div></div>
          </div>
          <span class="q-stat down">−5.2 units</span>
        </div>
      </div>
      <div class="quote rv" style="--d:.08s">
        <p>"I was convinced I had a hitter's-count read in MLB. Thirty flags in, I did, but only on righties. ScoutEdge found the split before I did. Now I only file the ones that matter."</p>
        <div class="q-foot">
          <div class="q-who">
            <div class="q-avi">DP</div>
            <div><div class="q-name">Daniel P.</div><div class="q-meta">MLB · 47 flags</div></div>
          </div>
          <span class="q-stat up">+8.1 units</span>
        </div>
      </div>
      <div class="quote rv" style="--d:.16s">
        <p>"My high-confidence rate is 34%. Average price is +310. That's a +4.4 point edge over break-even. First time in nine years I can actually prove I'm beating the market."</p>
        <div class="q-foot">
          <div class="q-who">
            <div class="q-avi">RS</div>
            <div><div class="q-name">Ryan S.</div><div class="q-meta">NFL · 112 flags</div></div>
          </div>
          <span class="q-stat up">+12.4 units</span>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="s" id="picks">
  <div class="wrap">
    <div class="pick-grid">
      <div>
        <span class="idx rv"><b>CH.05</b> Picks</span>
        <h2 class="h rv">Picks that show<br><span class="mut">their receipts.</span></h2>
        <div class="plist rv" style="--d:.1s">
          <div><span class="n">01</span><span>Every card ships with the read it came from, in plain words.</span></div>
          <div><span class="n">02</span><span>The tier's real hit rate and sample size, right next to the odds.</span></div>
          <div><span class="n">03</span><span>Closing-line value tracked after the fact. Good or bad.</span></div>
        </div>
        @if(! $inviteOnly)
          <div class="price rv" style="--d:.2s">
            <div class="amt">$29<small>/ month</small></div>
            <a href="{{ auth()->check() ? route('billing.checkout', ['plan' => 'picks']) : route('register', ['next' => 'picks']) }}" class="tlink">Get the picks →</a>
          </div>
        @else
          <div class="price rv" style="--d:.2s">
            <div style="font-family:var(--mono);font-size:13px;color:var(--text-mid);letter-spacing:.02em;max-width:360px;line-height:1.5">
              Invite-only preview · subscriber access opens later. Pricing appears here when it does.
            </div>
          </div>
        @endif
      </div>
      <div class="tilt rv" style="--d:.15s" id="tilt">
        <div class="card" id="card">
          <div class="glare"></div>
          <div class="top"><span class="pill"><i></i>High confidence · MLB</span><span class="mono" style="font-size:11px;color:var(--text-dim)">Sample view</span></div>
          <h4>Aaron Judge</h4>
          <div class="team">NYY · RF</div>
          <div class="market"><span style="font-size:15px">To hit a home run <span style="color:var(--text-dim)">· DraftKings</span></span><span class="odds">+240</span></div>
          <p class="why">Barrel rate up sharply over three games. Wind blowing out to right at 8 mph, facing a lefty who's allowed three homers in his last four starts.</p>
          <div class="cgrid">
            <div><div class="v">2d</div><div class="k">Window</div></div>
            <div><div class="v" style="color:var(--green)">34%</div><div class="k">Tier rate</div></div>
            <div><div class="v">n=21</div><div class="k">Sample</div></div>
          </div>
          <div class="clv"><span>Opened +240 → closed +205</span><b>CLV +4.9%</b></div>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="s" id="rules" style="padding-top:40px">
  <div class="wrap">
    <div class="shead">
      <div><span class="idx rv"><b>CH.08</b> House rules</span><h2 class="h rv">A number only means something <span class="mut">if it can't be gamed.</span></h2></div>
    </div>
    <div class="rules">
      <div class="rule rv">
        <div class="num">01</div>
        <span class="n">No undo button</span>
        <h3>Nothing gets deleted.</h3>
        <p>Every flag is permanent the moment it's filed. No hiding a bad read, no quietly trimming a bad week. The log earns its reputation by refusing to flatter you.</p>
        <div class="seal">SIGNED</div>
      </div>
      <div class="rule rv" style="--d:.08s">
        <div class="num">02</div>
        <span class="n">Silence counts</span>
        <h3>No call = a miss.</h3>
        <p>Let a window close without filing a verdict and it books as a miss. Exactly how your sportsbook would score it. The record never gets a convenient "I meant to."</p>
        <div class="seal">SIGNED</div>
      </div>
      <div class="rule rv" style="--d:.16s">
        <div class="num">03</div>
        <span class="n">No stale math</span>
        <h3>The number is always live.</h3>
        <p>Recomputed from every flag on every page load. No caching, no smoothing, no "as of last Friday." The hit rate you see is the hit rate right now.</p>
        <div class="seal">SIGNED</div>
      </div>
    </div>
  </div>
</section>

<section class="s" id="pricing">
  <div class="wrap">
    <div class="shead" style="grid-template-columns:1fr;text-align:center;margin-bottom:56px">
      <div><span class="idx rv"><b>CH.06</b> Pricing</span><h2 class="h rv">Free to log. <span class="mut">Pay only when you want the picks.</span></h2></div>
    </div>
    <div class="price-grid">
      <div class="plan rv">
        <div class="plan-name">Scouting Log</div>
        <div class="plan-amt">$0<small>/ forever</small></div>
        <div class="plan-sub">Everything you need to prove your own eye.</div>
        <ul>
          <li>Unlimited flags across MLB, NFL, NBA, NHL</li>
          <li>Verdict reminders on iPhone + email</li>
          <li>Rolling 60-day hit rate, by tier + sport</li>
          <li>Permanent record, nothing gets deleted</li>
        </ul>
        <a href="{{ $primaryCtaHref }}" class="btn btn-g plan-cta" style="align-self:flex-start">{{ $inviteOnly ? 'Log in' : 'Start logging free' }} <span class="ar">→</span></a>
      </div>

      <div class="plan featured rv" style="--d:.08s">
        <span class="plan-tag">Most popular</span>
        <div class="plan-name">The Picks</div>
        <div class="plan-amt">$29<small>/ month</small></div>
        <div class="plan-sub">The daily slate across every sport in season.</div>
        <ul>
          <li>Daily pick card, top-rated plays per game</li>
          <li>Edge Board, Parlay Builder, Backtest</li>
          <li>Historical hit-rate badge on every pick</li>
          <li>Line-shopping across major books</li>
          <li>Cancel anytime, no annual commitment</li>
        </ul>
        @php
            // Picks plan CTA. Three states, in precedence order:
            //   1. Guest + invite_required ON  → "Request access" (login route)
            //      — paid signup is gated behind manual onboarding in Phase 1.
            //   2. Guest + invite_required OFF → "Create account + subscribe"
            //      (register with ?next=picks so post-register redirects into
            //      Stripe Checkout).
            //   3. Authenticated                → "Start subscription" straight
            //      into Stripe Checkout for the picks plan.
            $picksCtaHref  = auth()->check()
                ? route('billing.checkout', ['plan' => 'picks'])
                : ($inviteOnly ? route('login') : route('register', ['next' => 'picks']));
            $picksCtaLabel = auth()->check()
                ? 'Start subscription'
                : ($inviteOnly ? 'Request access' : 'Create account + subscribe');
        @endphp
        <a href="{{ $picksCtaHref }}" class="btn btn-g plan-cta" style="align-self:flex-start">{{ $picksCtaLabel }} <span class="ar">→</span></a>
      </div>
    </div>
  </div>
</section>

<section class="s" id="faq" style="padding-top:40px">
  <div class="wrap">
    <div class="shead" style="grid-template-columns:1fr;text-align:center;margin-bottom:48px">
      <div><span class="idx rv"><b>CH.07</b> FAQ</span><h2 class="h rv">Questions <span class="mut">worth asking.</span></h2></div>
    </div>
    <div class="faq-list">
      <details class="faq rv">
        <summary>Is ScoutEdge a sportsbook?<span class="plus"></span></summary>
        <div class="ans">No. We don't take bets, hold funds, or move money. ScoutEdge is a scouting log, you file what you saw, we close the window and grade the verdict. You place bets wherever you already do.</div>
      </details>
      <details class="faq rv">
        <summary>Which sports are covered?<span class="plus"></span></summary>
        <div class="ans">MLB, NFL, NBA, and NHL. The daily slate pulls live rosters, lines, and matchups across all four whenever they're in season.</div>
      </details>
      <details class="faq rv">
        <summary>Can I cancel anytime?<span class="plus"></span></summary>
        <div class="ans">Yes. The picks subscription is month-to-month, cancel from your account page and the next billing cycle stops. Your log and historical record stay yours either way.</div>
      </details>
      <details class="faq rv">
        <summary>What counts as a "miss"?<span class="plus"></span></summary>
        <div class="ans">Any flag whose market condition didn't resolve in its favor before the window closed. Silence is a miss too, if you file a 2-day flag and never log a verdict, it's scored exactly as the market would score it.</div>
      </details>
      <details class="faq rv">
        <summary>Can I delete a flag I'm embarrassed about?<span class="plus"></span></summary>
        <div class="ans">No. Rule one: nothing gets deleted. The whole point of the record is that a bad week can't be quietly trimmed. If you don't want it on your log, don't file it.</div>
      </details>
      <details class="faq rv">
        <summary>Do you share data with sportsbooks?<span class="plus"></span></summary>
        <div class="ans">Never. Your flags, verdicts, and rate are yours. We don't sell data, we don't send it to books, and we don't share it with other users unless you explicitly post it.</div>
      </details>
    </div>
  </div>
</section>

<section class="final">
  <div class="wrap">
    <span class="idx rv"><b>CH.09</b> Your turn</span>
    <h2 class="rv">Next game,<br>just call it.</h2>
    <div class="final-row rv" style="--d:.1s">
      <p>Log your first flag tonight. In sixty days you'll know something most bettors never find out.</p>
      <a href="{{ $primaryCtaHref }}" class="btn btn-d">{{ $primaryCtaLabel }} <span class="ar">→</span></a>
    </div>
  </div>
  <div class="giant" aria-hidden="true"><span>HIT · MISS · HIT · HIT · MISS ·</span><span>HIT · MISS · HIT · HIT · MISS ·</span></div>
</section>

<footer>
  <div class="wrap">
    <div class="foot">
      <a href="{{ url('/') }}" class="logo"><img src="{{ asset('images/scoutedge-logo.webp') }}" alt="" class="logo-img" width="28" height="28" />ScoutEdge</a>
      <div class="foot-links">
        <a href="#how">How it works</a>
        <a href="#record">The record</a>
        <a href="{{ route('record') }}">Verified picks</a>
        <a href="#reads">Reads</a>
        <a href="#pricing">Pricing</a>
        <a href="#faq">FAQ</a>
        <a href="{{ route('login') }}">Log in</a>
        <a href="{{ route('legal.terms') }}">Terms</a>
        <a href="{{ route('legal.privacy') }}">Privacy</a>
        <a href="{{ route('contact') }}">Contact</a>
        <a href="{{ route('responsible-gambling') }}">Responsible Gambling</a>
      </div>
    </div>
    <div class="legal"><span>© {{ date('Y') }} ScoutEdge. Not a sportsbook. No bets are placed here.</span><span>21+ · Gambling problem? Call <a href="tel:1-800-426-2537">1-800-GAMBLER</a></span></div>
  </div>
</footer>

<div class="tip" id="tip"><div class="t1"></div><div class="t2"></div></div>

<script>
const $=s=>document.querySelector(s), $$=s=>[...document.querySelectorAll(s)];
const RM=matchMedia('(prefers-reduced-motion: reduce)').matches;
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
requestAnimationFrame(()=>document.body.classList.add('loaded'));

let lastY=0;
addEventListener('scroll',()=>{const y=scrollY;const n=$('#nav');n.classList.toggle('solid',y>20);n.classList.toggle('hide',y>lastY&&y>400);lastY=y},{passive:true});

$('#hero').addEventListener('mousemove',e=>{const r=e.currentTarget.getBoundingClientRect();const s=$('.spot');s.style.setProperty('--mx',(e.clientX-r.left)+'px');s.style.setProperty('--my',(e.clientY-r.top)+'px')});

const io=new IntersectionObserver(es=>es.forEach(e=>{if(e.isIntersecting){e.target.classList.add('in');io.unobserve(e.target)}}),{threshold:.15});
$$('.rv').forEach(el=>io.observe(el));

const T=[['Judge','HR','h','HIT'],['Alvarez','2+ TB','p','0d'],['Kupp','1+ TD','m','MISS'],['Carroll','Stolen base','h','HIT'],['Greene','1+ hit','m','MISS'],['Soto','HR','h','HIT'],['Witt Jr.','Stolen base','p','1d'],['Ohtani','3+ TB','h','HIT'],['Bijan Robinson','Anytime TD','h','HIT'],['Chourio','2+ hits','p','2d'],['Nacua','60+ rec yds','h','HIT']];
const th=T.map(t=>`<span>${t[0]} <span style="color:var(--text-dim)">${t[1]}</span> <b class="${t[2]}">${t[3]}</b></span>`).join('');
$('#tape').innerHTML=th+th;

const F=[
 {n:'Yordan Alvarez',t:'HOU · DH · 2+ TOTAL BASES',s:'MLB',r:'Squaring up the high fastball again, barreled 3 of his last 5.',tier:0,win:1,v:'HIT',rec:'27.9%'},
 {n:'Bijan Robinson',t:'ATL · RB · ANYTIME TD',s:'NFL',r:'Goal-line touches trending up. Rams D allowed a TD to a lead back in each of the last three.',tier:0,win:0,v:'HIT',rec:'28.4%'},
 {n:'Corbin Carroll',t:'ARI · RF · STOLEN BASE',s:'MLB',r:"His jumps are back, and this pitcher is slow to the plate. He goes.",tier:0,win:1,v:'HIT',rec:'27.9%'}
];
let no=248;
async function type(el,txt,ms){el.textContent='';for(const ch of txt){el.textContent+=ch;await sleep(ms+Math.random()*ms)}}
function setChips(id,i,amb){$$(id+' .chip').forEach((c,k)=>{c.classList.toggle('on',k===i);c.classList.toggle('amb',!!amb&&k===i)})}
function fmt(s){const h=String(Math.floor(s/3600)).padStart(2,'0'),m=String(Math.floor(s%3600/60)).padStart(2,'0'),x=String(Math.floor(s%60)).padStart(2,'0');return`${h}:${m}:${x}`}
async function loop(){
  const st=$('#stamp'),clock=$('#sClock'),drain=$('#sDrain'),rec=$('#sRec'),slip=$('#slip');
  for(let i=0;;i=(i+1)%F.length){
    const f=F[i];
    st.className='stamp';clock.classList.remove('live');clock.textContent='--:--:--';drain.style.transition='none';drain.style.transform='scaleX(0)';
    setChips('#sTier',-1);setChips('#sWin',-1);
    $('#sSport').textContent=f.s;$('#sNo').textContent='Flag № 0'+(no++);$('#sName').textContent='';$('#sTeam').textContent='';$('#sRead').textContent='';
    $('#caret').style.display='inline-block';
    await sleep(500);
    await type($('#sName'),f.n,30);
    $('#sTeam').textContent=f.t;
    await sleep(250);
    await type($('#sRead'),f.r,16);
    await sleep(300);setChips('#sTier',f.tier,f.tier===1);
    await sleep(350);setChips('#sWin',f.win);
    await sleep(400);$('#caret').style.display='none';
    const total=(f.win+1)*86400;clock.classList.add('live');
    drain.offsetWidth;drain.style.transition='transform 2.4s linear';drain.style.transform='scaleX(1)';
    const t0=performance.now();
    await new Promise(res=>{(function tick(){const p=Math.min((performance.now()-t0)/2400,1);clock.textContent=fmt(total*(1-p));p<1?requestAnimationFrame(tick):res()})()});
    st.textContent=f.v;st.className='stamp'+(f.v==='MISS'?' miss':'');st.offsetWidth;st.classList.add('go');
    await sleep(260);slip.classList.add('shake');setTimeout(()=>slip.classList.remove('shake'),400);
    rec.textContent=f.rec;rec.classList.toggle('down',f.v==='MISS');
    setTimeout(()=>rec.classList.remove('down'),1200);
    await sleep(2600);
  }
}
if(RM){const f=F[0];$('#sName').textContent=f.n;$('#sTeam').textContent=f.t;$('#sRead').textContent=f.r;$('#caret').style.display='none';setChips('#sTier',0);setChips('#sWin',1);$('#sClock').textContent='47:59:12';$('#stamp').style.opacity='.95';$('#stamp').style.transform='translate(-50%,-50%) rotate(-14deg)'}else loop();

const so=new IntersectionObserver(es=>es.forEach(e=>{if(e.isIntersecting){const s=e.target.dataset.s;$$('.step').forEach(x=>x.classList.toggle('on',x.dataset.s===s));$$('.sc').forEach(x=>x.classList.toggle('on',x.dataset.s===s))}}),{rootMargin:'-45% 0px -45% 0px'});
$$('.step').forEach(s=>so.observe(s));

const P=[['Judge','HR'],['Alvarez','2+ TB'],['Soto','HR'],['Carroll','Stolen base'],['Tucker','2+ TB'],['Ohtani','3+ TB'],['Bijan Robinson','Anytime TD'],['Greene','1+ hit'],['Witt Jr.','Stolen base'],['Nacua','60+ rec yds'],['Kyren Williams','Anytime TD'],['Chourio','2+ hits'],['Riley','HR'],['Henderson','2+ hits']];
let seed=7;const rnd=()=>(seed=(seed*9301+49297)%233280)/233280;
const hitIdx=new Set();while(hitIdx.size<16)hitIdx.add(Math.floor(rnd()*58));
const heat=$('#heat');const cells=[];
for(let i=0;i<73;i++){const c=document.createElement('div');const k=i>=58?'p':hitIdx.has(i)?'h':'m';c.className='cell '+k;c.style.setProperty('--d',(i*12)+'ms');const pl=P[Math.floor(rnd()*P.length)];const day=60-Math.floor(i*60/73);c.dataset.a=pl[0]+' · '+pl[1];c.dataset.b=(k==='h'?'HIT':k==='m'?'MISS':'PENDING')+' · '+day+'d ago';heat.appendChild(c)}
const tip=$('#tip');
heat.addEventListener('mousemove',e=>{const c=e.target.closest('.cell');if(!c){tip.classList.remove('on');return}tip.querySelector('.t1').textContent=c.dataset.a;const b=tip.querySelector('.t2');b.textContent=c.dataset.b;b.style.color=c.classList.contains('h')?'var(--green)':c.classList.contains('m')?'var(--red)':'var(--amber)';tip.style.left=(e.clientX+14)+'px';tip.style.top=(e.clientY+14)+'px';tip.classList.add('on')});
heat.addEventListener('mouseleave',()=>tip.classList.remove('on'));

const ro=new IntersectionObserver(es=>es.forEach(e=>{if(!e.isIntersecting)return;ro.disconnect();const el=$('#rateNum');if(RM){el.textContent='27.4';return}const t0=performance.now();(function f(){const p=Math.min((performance.now()-t0)/1600,1);el.textContent=(27.4*(1-Math.pow(1-p,3))).toFixed(1);if(p<1)requestAnimationFrame(f)})()}),{threshold:.4});
ro.observe($('#rateBox'));

const tilt=$('#tilt'),card=$('#card');
if(!RM&&matchMedia('(hover:hover)').matches){
  tilt.addEventListener('mousemove',e=>{const r=tilt.getBoundingClientRect();const x=(e.clientX-r.left)/r.width,y=(e.clientY-r.top)/r.height;card.style.transform=`rotateY(${(x-.5)*14}deg) rotateX(${(.5-y)*12}deg)`;card.style.setProperty('--gx',x*100+'%');card.style.setProperty('--gy',y*100+'%')});
  tilt.addEventListener('mouseleave',()=>{card.style.transition='transform .6s var(--ease)';card.style.transform='';setTimeout(()=>card.style.transition='',600)});
}
</script>
</body>
</html>
