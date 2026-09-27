<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="color-scheme" content="dark">
<title>{{ config('app.name', 'ScoutEdge') }} — The Scouting Log</title>

{{-- SEO + share-preview metadata. Description drives Google's SERP
     snippet + inline preview cards in Slack, Discord, iMessage, Twitter.
     og:image uses the same round ScoutEdge logo asset we already ship
     so link unfurls carry brand instantly. --}}
<meta name="description" content="ScoutEdge is a personal scouting log for sports bettors — file reads, watch the window close, and prove the edge with a hit rate that has to survive every miss.">
<link rel="canonical" href="{{ url('/') }}">

<meta property="og:type"        content="website">
<meta property="og:title"       content="ScoutEdge — The Scouting Log">
<meta property="og:description" content="File a read. Watch it close. Prove the edge — with a hit rate that has to survive every miss.">
<meta property="og:url"         content="{{ url('/') }}">
<meta property="og:image"       content="{{ asset('images/scoutedge-logo.webp') }}">
<meta property="og:site_name"   content="ScoutEdge">

<meta name="twitter:card"        content="summary_large_image">
<meta name="twitter:title"       content="ScoutEdge — The Scouting Log">
<meta name="twitter:description" content="File a read. Watch it close. Prove the edge — with a hit rate that has to survive every miss.">
<meta name="twitter:image"       content="{{ asset('images/scoutedge-logo.webp') }}">

<meta name="theme-color" content="#0A0E1A">
<meta name="robots" content="index, follow">

<link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
<link rel="apple-touch-icon" href="{{ asset('images/scoutedge-logo.webp') }}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root {
  --canvas: #05070E;
  --navy: #0A0E1A;
  --slate: #141928;
  --slate-mid: #1E2538;
  --slate-edge: #252D42;
  --green: #00FF87;
  --green-dim: #00C869;
  --amber: #FFB547;
  --red: #FF5C5C;
  --watch: #6B7A99;
  --text: #F0F4FF;
  --text-strong: #B8C0D0;
  --text-mid: #8892A4;
  --text-dim: #4D5568;
  --border: rgba(255,255,255,0.06);
  --border-soft: rgba(255,255,255,0.09);
}
* { box-sizing: border-box; margin: 0; padding: 0; }
::selection { background: var(--green); color: var(--canvas); }
html { scroll-behavior: smooth; }
body {
  background: var(--canvas);
  color: var(--text);
  font-family: 'Space Grotesk', system-ui, sans-serif;
  font-size: 15px;
  line-height: 1.5;
  -webkit-font-smoothing: antialiased;
  overflow-x: hidden;
}
a { color: inherit; text-decoration: none; }

/* ─────────── NAV ─────────── */
nav {
  position: fixed; top: 0; left: 0; right: 0; z-index: 100;
  padding: 20px 32px;
  display: flex; align-items: center; justify-content: space-between;
}
.nav-inner {
  max-width: 1240px; width: 100%; margin: 0 auto;
  display: flex; align-items: center; justify-content: space-between;
  padding: 8px 20px 8px 24px;
  background: rgba(10, 14, 26, 0.6);
  backdrop-filter: blur(16px) saturate(140%);
  border: 1px solid var(--border);
  border-radius: 999px;
}
.wm { display: flex; align-items: center; gap: 10px; }
.wm .mark {
  width: 32px; height: 32px;
  display: grid; place-items: center;
  position: relative;
  color: var(--text);
  flex-shrink: 0;
}
.wm .mark svg { width: 100%; height: 100%; overflow: visible; }
.wm .mark .pulse {
  fill: var(--green);
  filter: drop-shadow(0 0 6px rgba(0,255,135,0.85));
  animation: markPulse 1.8s ease-in-out infinite;
}
@keyframes markPulse {
  0%,100% { opacity: 1; transform: scale(1); transform-origin: 18px 6px; }
  50% { opacity: 0.55; transform: scale(0.82); transform-origin: 18px 6px; }
}
.wm .name { font-weight: 600; font-size: 15px; letter-spacing: -0.01em; }
.wm .name .sub { color: var(--text-dim); font-weight: 400; margin-left: 6px; font-size: 13px; }
.nav-links { display: flex; align-items: center; gap: 8px; }
.nav-links a.link {
  padding: 8px 14px; font-size: 13px; color: var(--text-mid);
  border-radius: 999px;
}
.nav-links a.link:hover { color: var(--text); background: rgba(255,255,255,0.03); }
.nav-links a.login {
  padding: 10px 18px; background: var(--text); color: var(--canvas);
  border-radius: 999px; font-size: 13px; font-weight: 600;
  display: flex; align-items: center; gap: 6px;
}
.nav-links a.login:hover { background: var(--green); }
@media (max-width: 780px) {
  .nav-links .hide-sm { display: none; }
  nav { padding: 14px 16px; }
  .nav-inner { padding: 6px 10px 6px 14px; gap: 8px; min-width: 0; }
  /* Drop the subtitle at narrow widths so the brand + Log-in fit inside
     the pill without clipping. min-width:0 on the pill lets flex shrink. */
  .wm { min-width: 0; flex-shrink: 1; overflow: hidden; }
  .wm .name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .wm .name .sub { display: none; }
}

/* ─────────── HERO ─────────── */
.hero {
  position: relative;
  padding: 180px 24px 80px;
  text-align: center;
  overflow: hidden;
}
/* soft ambient glow behind hero */
.hero::before {
  content: "";
  position: absolute; top: -100px; left: 50%; transform: translateX(-50%);
  width: 900px; height: 900px; max-width: 130vw;
  background: radial-gradient(circle at 50% 30%, rgba(0,255,135,0.18), rgba(0,255,135,0.05) 30%, transparent 60%);
  pointer-events: none; z-index: 0;
}
.hero::after {
  content: "";
  position: absolute; top: 0; left: 0; right: 0; height: 500px;
  background:
    radial-gradient(ellipse 80% 60% at 50% 0%, rgba(0,255,135,0.06), transparent 70%);
  pointer-events: none; z-index: 0;
}
.hero > * { position: relative; z-index: 1; }

.eyebrow-pill {
  display: inline-flex; align-items: center; gap: 10px;
  padding: 7px 14px 7px 12px;
  background: rgba(0,255,135,0.06);
  border: 1px solid rgba(0,255,135,0.18);
  border-radius: 999px;
  font-size: 12px; color: var(--green);
  letter-spacing: 0.02em;
  margin-bottom: 32px;
  white-space: nowrap;
  max-width: 100%;
}
.eyebrow-pill > span { white-space: nowrap; }
@media (max-width: 560px) { .eyebrow-pill .hide-xs { display: none; } }
.eyebrow-pill .live-dot {
  width: 7px; height: 7px; border-radius: 50%;
  background: var(--green);
  box-shadow: 0 0 10px var(--green);
  animation: pulse 1.6s ease-in-out infinite;
}
@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.4} }
.eyebrow-pill .sep { color: rgba(0,255,135,0.35); }
.eyebrow-pill .mono { font-family: 'JetBrains Mono', monospace; font-size: 11px; letter-spacing: 0.06em; color: rgba(0,255,135,0.8); }

.hero h1 {
  font-size: clamp(36px, 7vw, 88px);
  font-weight: 500;
  letter-spacing: -0.035em;
  line-height: 1.02;
  color: var(--text);
  max-width: 920px;
  margin: 0 auto 24px;
}
.hero h1 .accent {
  color: var(--green);
  font-weight: 500;
}
.hero p.lede {
  font-size: clamp(16px, 1.4vw, 19px);
  color: var(--text-mid);
  max-width: 560px;
  margin: 0 auto 44px;
  line-height: 1.5;
}
.hero p.lede em { color: var(--text-strong); font-style: normal; }

.hero-cta { display: flex; gap: 12px; justify-content: center; align-items: center; flex-wrap: wrap; margin-bottom: 20px; }
.btn-primary {
  display: inline-flex; align-items: center; gap: 10px;
  padding: 14px 22px;
  background: var(--green); color: var(--canvas);
  font-size: 14px; font-weight: 600;
  border-radius: 999px;
  box-shadow: 0 8px 28px -8px rgba(0,255,135,0.6), inset 0 1px 0 rgba(255,255,255,0.3);
  transition: transform .2s ease, box-shadow .2s ease;
}
.btn-primary:hover { transform: translateY(-1px); box-shadow: 0 12px 32px -6px rgba(0,255,135,0.7), inset 0 1px 0 rgba(255,255,255,0.3); }
.btn-primary .arrow { font-family: 'JetBrains Mono', monospace; font-weight: 500; }
.btn-secondary {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 14px 20px;
  background: transparent; color: var(--text);
  font-size: 14px; font-weight: 500;
  border-radius: 999px;
  border: 1px solid var(--border-soft);
}
.btn-secondary:hover { background: rgba(255,255,255,0.03); border-color: rgba(255,255,255,0.16); }
.hero-hint {
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  color: var(--text-dim);
  letter-spacing: 0.04em;
}
.hero-hint .kbd {
  display: inline-block; padding: 2px 7px;
  background: rgba(255,255,255,0.05);
  border: 1px solid var(--border);
  border-radius: 5px; color: var(--text-mid);
  margin: 0 2px; font-size: 10px;
}

/* ─────────── APP PREVIEW CARD (floating) ─────────── */
.preview-wrap {
  position: relative;
  max-width: 1080px; margin: 80px auto 0;
  padding: 0 24px;
}
.preview-wrap::before {
  content: ""; position: absolute; top: -60px; left: 50%; transform: translateX(-50%);
  width: 60%; height: 200px;
  background: radial-gradient(ellipse at 50% 0%, rgba(0,255,135,0.25), transparent 65%);
  pointer-events: none;
  filter: blur(30px);
}
.preview {
  position: relative;
  background: linear-gradient(160deg, rgba(20,25,40,0.95) 0%, rgba(10,14,26,0.98) 100%);
  border: 1px solid var(--border-soft);
  border-radius: 24px;
  padding: 20px;
  box-shadow:
    0 40px 80px -20px rgba(0,0,0,0.6),
    inset 0 1px 0 rgba(255,255,255,0.06);
}
.preview-topbar { display: flex; justify-content: space-between; align-items: center; padding: 6px 10px 20px; border-bottom: 1px solid var(--border); margin-bottom: 20px; }
.preview-tabs { display: flex; gap: 6px; }
.preview-tabs .t { width: 10px; height: 10px; border-radius: 50%; background: var(--slate-edge); }
.preview-topbar .path { font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--text-dim); letter-spacing: 0.06em; }
.preview-topbar .status { font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--green); display: flex; align-items: center; gap: 6px; }
.preview-topbar .status .d { width: 6px; height: 6px; border-radius: 50%; background: var(--green); animation: pulse 1.6s ease-in-out infinite; }

.preview-body { display: grid; grid-template-columns: 1.2fr 1fr; gap: 20px; }
@media (max-width: 780px) { .preview-body { grid-template-columns: 1fr; } }

.stat-card {
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 18px;
  padding: 28px;
  position: relative; overflow: hidden;
}
.stat-card::before {
  content: ""; position: absolute; top: 0; right: 0; width: 200px; height: 200px;
  background: radial-gradient(circle at top right, rgba(0,255,135,0.1), transparent 60%);
  pointer-events: none;
}
.stat-card .lbl { font-family: 'JetBrains Mono', monospace; font-size: 10.5px; color: var(--text-dim); letter-spacing: 0.14em; text-transform: uppercase; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; }
.stat-card .lbl .delta { display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; background: rgba(0,255,135,0.1); border-radius: 999px; color: var(--green); font-family: 'JetBrains Mono', monospace; font-size: 10px; letter-spacing: 0.04em; text-transform: none; }
.stat-card .big {
  font-family: 'JetBrains Mono', monospace;
  font-weight: 500;
  font-size: clamp(70px, 9vw, 108px);
  letter-spacing: -0.05em;
  line-height: 0.9;
  color: var(--green);
}
.stat-card .big .pct { color: rgba(0,255,135,0.4); font-size: 0.4em; margin-left: 6px; vertical-align: super; font-weight: 400; }
.stat-card .foot { display: flex; gap: 32px; margin-top: 28px; padding-top: 20px; border-top: 1px solid var(--border); }
.stat-card .foot .col .v { font-family: 'JetBrains Mono', monospace; font-size: 20px; color: var(--text); font-weight: 500; letter-spacing: -0.02em; }
.stat-card .foot .col .k { font-family: 'JetBrains Mono', monospace; font-size: 10px; color: var(--text-dim); letter-spacing: 0.12em; text-transform: uppercase; margin-top: 4px; }
.stat-card .foot .col.pending .v { color: var(--amber); }

.tape-card {
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 18px;
  padding: 24px;
}
.tape-card .lbl { font-family: 'JetBrains Mono', monospace; font-size: 10.5px; color: var(--text-dim); letter-spacing: 0.14em; text-transform: uppercase; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
.tape-card .lbl .dot { width: 6px; height: 6px; border-radius: 50%; background: var(--green); animation: pulse 1.6s ease-in-out infinite; }
.tape-list { display: flex; flex-direction: column; gap: 2px; }
.tape-row {
  display: grid; grid-template-columns: 60px 1fr auto; gap: 12px;
  padding: 12px 4px;
  border-bottom: 1px dashed var(--border);
  align-items: center;
}
.tape-row:last-child { border-bottom: none; }
.tape-row .t { font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--text-dim); letter-spacing: 0.04em; }
.tape-row .who { font-size: 13.5px; color: var(--text); font-weight: 500; }
.tape-row .who .prop { color: var(--text-mid); font-weight: 400; margin-left: 6px; font-size: 12px; }
.tape-row .r { font-family: 'JetBrains Mono', monospace; font-size: 11px; letter-spacing: 0.1em; padding: 4px 10px; border-radius: 999px; }
.tape-row .r.g { color: var(--green); background: rgba(0,255,135,0.08); }
.tape-row .r.a { color: var(--amber); background: rgba(255,181,71,0.08); }
.tape-row .r.rd { color: var(--red); background: rgba(255,92,92,0.06); }

/* ─────────── HOW IT WORKS (cards from reference) ─────────── */
.section {
  padding: 140px 24px;
  position: relative;
}
.section-inner { max-width: 1240px; margin: 0 auto; }
.section-title {
  text-align: center;
  margin-bottom: 72px;
}
.section-title .tag {
  display: inline-block; padding: 6px 12px;
  background: rgba(255,255,255,0.03);
  border: 1px solid var(--border);
  border-radius: 999px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px; letter-spacing: 0.14em;
  color: var(--text-mid);
  text-transform: uppercase;
  margin-bottom: 20px;
}
.section-title h2 {
  font-size: clamp(32px, 4.4vw, 56px);
  font-weight: 500;
  letter-spacing: -0.03em;
  line-height: 1.05;
  color: var(--text);
  max-width: 780px;
  margin: 0 auto 16px;
}
.section-title h2 .accent { color: var(--green); }
.section-title p {
  color: var(--text-mid);
  font-size: 16px;
  max-width: 520px;
  margin: 0 auto;
  line-height: 1.55;
}

.step-cards {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 12px;
}
@media (max-width: 1000px) { .step-cards { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 560px) { .step-cards { grid-template-columns: 1fr; } }

.step {
  position: relative;
  background: linear-gradient(180deg, rgba(20,25,40,0.6) 0%, rgba(10,14,26,0.6) 100%);
  border: 1px solid var(--border);
  border-radius: 24px;
  padding: 24px;
  min-height: 320px;
  display: flex; flex-direction: column; justify-content: space-between;
  overflow: hidden;
  transition: transform .3s ease, border-color .3s ease;
}
.step:hover { transform: translateY(-4px); border-color: var(--border-soft); }
.step::before {
  content: "";
  position: absolute; top: 0; left: 0; right: 0; height: 60%;
  background: radial-gradient(ellipse 80% 60% at 50% 0%, var(--glow), transparent 70%);
  pointer-events: none; opacity: 0.5;
}
.step.observe { --glow: rgba(107,122,153,0.18); }
.step.log { --glow: rgba(0,255,135,0.22); }
.step.verdict { --glow: rgba(255,181,71,0.22); }
.step.proof { --glow: rgba(0,255,135,0.28); }
.step.log { border-color: rgba(0,255,135,0.15); }

.step .head { position: relative; display: flex; justify-content: space-between; align-items: center; }
.step-pill {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 6px 12px 6px 10px;
  background: rgba(10,14,26,0.7);
  border: 1px solid var(--border-soft);
  border-radius: 999px;
  font-size: 12px; color: var(--text-strong); font-weight: 500;
}
.step-pill .d { width: 8px; height: 8px; border-radius: 50%; border: 1.5px solid; }
.step.observe .step-pill .d { border-color: var(--watch); }
.step.log .step-pill { border-color: rgba(0,255,135,0.4); color: var(--green); }
.step.log .step-pill .d { border-color: var(--green); background: rgba(0,255,135,0.3); }
.step.verdict .step-pill { border-color: rgba(255,181,71,0.35); color: var(--amber); }
.step.verdict .step-pill .d { border-color: var(--amber); background: rgba(255,181,71,0.3); }
.step.proof .step-pill { border-color: rgba(0,255,135,0.4); color: var(--green); }
.step.proof .step-pill .d { border-color: var(--green); background: rgba(0,255,135,0.3); }
.step .num {
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px; color: var(--text-dim); letter-spacing: 0.14em;
}

.step .middle {
  flex: 1;
  display: flex; align-items: center; justify-content: center;
  padding: 20px 0;
  position: relative;
}
.step .glyph {
  font-family: 'JetBrains Mono', monospace;
  font-weight: 500;
  font-size: 88px;
  line-height: 1;
  color: var(--text);
  letter-spacing: -0.05em;
  opacity: 0.9;
}
.step.log .glyph { color: var(--green); }
.step.verdict .glyph { color: var(--amber); }
.step.proof .glyph { color: var(--green); }

.step .body h4 {
  font-size: 20px; font-weight: 500; letter-spacing: -0.015em;
  color: var(--text); margin-bottom: 8px; line-height: 1.2;
}
.step .body p {
  color: var(--text-mid); font-size: 13.5px;
  line-height: 1.55;
}

/* ─────────── STEP INDICATOR (from reference img 2) ─────────── */
.steps-indicator {
  display: flex; align-items: center;
  gap: 0;
  padding: 6px;
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 999px;
  margin: 0 auto 48px;
  max-width: 620px;
  width: fit-content;
}
.steps-indicator .item {
  padding: 10px 20px;
  display: flex; align-items: center; gap: 10px;
  font-size: 14px;
  color: var(--text-mid);
  border-radius: 999px;
  transition: background .2s;
  cursor: default;
}
.steps-indicator .item .n {
  width: 26px; height: 26px; border-radius: 50%;
  background: rgba(255,255,255,0.05);
  color: var(--text-mid);
  display: grid; place-items: center;
  font-family: 'JetBrains Mono', monospace; font-size: 12px; font-weight: 500;
}
.steps-indicator .item.active { background: rgba(0,255,135,0.08); color: var(--text); }
.steps-indicator .item.active .n { background: var(--green); color: var(--canvas); box-shadow: 0 0 12px rgba(0,255,135,0.5); }
@media (max-width: 700px) { .steps-indicator .item { padding: 8px 14px; font-size: 13px; } .steps-indicator .item .n { width: 22px; height: 22px; font-size: 11px; } }

/* ─────────── PICK CARD SECTION ─────────── */
.pick-section {
  padding: 140px 24px;
  border-top: 1px solid var(--border);
  position: relative;
}
.pick-section::before {
  content: ""; position: absolute; inset: 0;
  background: radial-gradient(ellipse 60% 40% at 50% 30%, rgba(0,255,135,0.05), transparent 60%);
  pointer-events: none;
}
.pick-inner { max-width: 1080px; margin: 0 auto; position: relative; }
.pick-grid { display: grid; grid-template-columns: 1fr 1.1fr; gap: 60px; align-items: center; }
@media (max-width: 900px) { .pick-grid { grid-template-columns: 1fr; gap: 40px; } }
.pick-copy h3 {
  font-size: clamp(30px, 3.6vw, 44px);
  font-weight: 500; letter-spacing: -0.025em; line-height: 1.1;
  margin-bottom: 20px;
}
.pick-copy h3 .accent { color: var(--green); }
.pick-copy p { color: var(--text-mid); font-size: 16px; line-height: 1.6; margin-bottom: 16px; max-width: 440px; }
.pick-copy p em { color: var(--text); font-style: normal; font-weight: 500; }
.pick-copy .price-row {
  margin-top: 32px; padding-top: 24px; border-top: 1px solid var(--border);
  display: flex; align-items: baseline; gap: 16px;
}
.pick-copy .price-row .p { font-family: 'JetBrains Mono', monospace; font-size: 28px; color: var(--text); font-weight: 500; letter-spacing: -0.02em; }
.pick-copy .price-row .u { color: var(--text-dim); font-size: 13px; }

.pick-card {
  background: linear-gradient(160deg, rgba(20,25,40,0.9) 0%, rgba(10,14,26,0.95) 100%);
  border: 1px solid var(--border-soft);
  border-radius: 24px;
  padding: 28px;
  position: relative;
  box-shadow: 0 40px 80px -30px rgba(0,0,0,0.6);
}
.pick-card::before {
  content: ""; position: absolute; top: 0; right: 0; width: 220px; height: 220px;
  background: radial-gradient(circle at top right, rgba(0,255,135,0.15), transparent 65%);
  border-radius: 24px;
  pointer-events: none;
}
.pick-card-head {
  display: flex; justify-content: space-between; align-items: flex-start;
  padding-bottom: 20px;
  border-bottom: 1px solid var(--border);
}
.pick-card .tag {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 6px 12px 6px 10px;
  background: rgba(0,255,135,0.08);
  border: 1px solid rgba(0,255,135,0.25);
  border-radius: 999px;
  font-size: 12px; color: var(--green);
}
.pick-card .tag .d { width: 6px; height: 6px; border-radius: 50%; background: var(--green); box-shadow: 0 0 8px var(--green); }
.pick-card .id { font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--text-dim); letter-spacing: 0.06em; text-align: right; line-height: 1.5; }
.pick-card .name { font-size: 34px; font-weight: 500; letter-spacing: -0.025em; line-height: 1; margin-top: 24px; }
.pick-card .team { font-family: 'JetBrains Mono', monospace; font-size: 12px; color: var(--text-dim); letter-spacing: 0.08em; margin-top: 10px; }
.pick-card .prop {
  margin-top: 22px; padding: 14px 16px;
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 14px;
  display: flex; justify-content: space-between; align-items: center;
  font-family: 'JetBrains Mono', monospace; font-size: 13px;
}
.pick-card .prop .l { color: var(--text-strong); }
.pick-card .prop .odds { color: var(--green); font-weight: 500; }
.pick-card .note { margin-top: 20px; color: var(--text-strong); font-size: 14px; line-height: 1.55; }
.pick-card .note .k { display: block; font-family: 'JetBrains Mono', monospace; font-size: 10px; color: var(--text-dim); letter-spacing: 0.14em; text-transform: uppercase; margin-bottom: 8px; }
.pick-card .stats {
  display: grid; grid-template-columns: repeat(3, 1fr);
  gap: 8px; margin-top: 24px;
}
.pick-card .stat {
  padding: 14px 12px;
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 12px;
  text-align: center;
}
.pick-card .stat .v { font-family: 'JetBrains Mono', monospace; font-size: 18px; color: var(--text); font-weight: 500; letter-spacing: -0.01em; }
.pick-card .stat .v.g { color: var(--green); }
.pick-card .stat .k { font-family: 'JetBrains Mono', monospace; font-size: 9.5px; color: var(--text-dim); letter-spacing: 0.14em; text-transform: uppercase; margin-top: 6px; }

/* ─────────── PRINCIPLES ─────────── */
.principles {
  padding: 140px 24px;
  border-top: 1px solid var(--border);
}
.principles-inner { max-width: 1080px; margin: 0 auto; }
.principle-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
@media (max-width: 800px) { .principle-grid { grid-template-columns: 1fr; } }
.principle {
  padding: 32px 28px;
  background: rgba(255,255,255,0.02);
  border: 1px solid var(--border);
  border-radius: 20px;
  position: relative;
  overflow: hidden;
}
.principle .n {
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px; letter-spacing: 0.14em;
  color: var(--green);
  margin-bottom: 24px;
  display: inline-block;
  padding: 4px 10px;
  background: rgba(0,255,135,0.06);
  border-radius: 999px;
}
.principle h4 {
  font-size: 22px; font-weight: 500; letter-spacing: -0.02em;
  line-height: 1.2; margin-bottom: 10px;
}
.principle p { color: var(--text-mid); font-size: 14px; line-height: 1.6; }

/* ─────────── FINAL CTA ─────────── */
.final {
  padding: 180px 24px 120px;
  border-top: 1px solid var(--border);
  text-align: center;
  position: relative;
  overflow: hidden;
}
.final::before {
  content: ""; position: absolute; top: 20%; left: 50%; transform: translateX(-50%);
  width: 800px; height: 800px; max-width: 120vw;
  background: radial-gradient(circle, rgba(0,255,135,0.18), rgba(0,255,135,0.04) 30%, transparent 60%);
  pointer-events: none;
}
.final > * { position: relative; z-index: 1; }
.final h2 {
  font-size: clamp(44px, 6.5vw, 88px);
  font-weight: 500;
  letter-spacing: -0.035em;
  line-height: 1.02;
  max-width: 800px;
  margin: 24px auto 20px;
}
.final h2 .accent { color: var(--green); }
.final p {
  color: var(--text-mid);
  font-size: 17px;
  max-width: 460px;
  margin: 0 auto 40px;
  line-height: 1.55;
}
.final .btn-primary { padding: 16px 26px; font-size: 15px; }

/* ─────────── FOOTER ─────────── */
footer {
  border-top: 1px solid var(--border);
  padding: 48px 24px;
}
.foot-inner {
  max-width: 1240px; margin: 0 auto;
  display: flex; justify-content: space-between; align-items: center; gap: 24px; flex-wrap: wrap;
}
.foot-left { display: flex; align-items: center; gap: 12px; font-size: 13px; color: var(--text-mid); }
.foot-links { display: flex; gap: 24px; font-size: 12px; color: var(--text-dim); }
.foot-links a:hover { color: var(--text-mid); }
</style>
</head>
<body>

<!-- NAV -->
<nav>
  <div class="nav-inner">
    <a href="{{ url('/') }}" class="wm">
      <div class="mark" style="border-radius: 50%; overflow: hidden;">
        <img
          src="{{ asset('images/scoutedge-logo.webp') }}"
          alt="ScoutEdge"
          style="width: 100%; height: 100%; display: block; object-fit: cover;"
        >
      </div>
      <div class="name">ScoutEdge<span class="sub">The Scouting Log</span></div>
    </a>
    <div class="nav-links">
      <a href="#how" class="link hide-sm">How it works</a>
      <a href="#picks" class="link hide-sm">Picks</a>
      <a href="#principles" class="link hide-sm">Principles</a>
      @auth
        <a href="{{ url('/dashboard') }}" class="login">Enter <span style="opacity:.6;font-family:'JetBrains Mono',monospace;">↵</span></a>
      @else
        <a href="{{ route('login') }}" class="login">Log in <span style="opacity:.6;font-family:'JetBrains Mono',monospace;">↵</span></a>
      @endauth
    </div>
  </div>
</nav>

<!-- HERO -->
<section class="hero">
  <div class="eyebrow-pill">
    <span class="live-dot"></span>
    <span>Live now</span>
    <span class="sep hide-xs">·</span>
    <span class="mono hide-xs">Sample view · MLB</span>
  </div>
  <h1>The scouting log for bettors<br>who <span class="accent">watch the games.</span></h1>
  <p class="lede">
    File a read. Watch it close. Prove the edge — with a hit rate that <em>has to survive every miss.</em>
  </p>
  <div class="hero-cta">
    @auth
      <a href="{{ url('/dashboard') }}" class="btn-primary">Enter the terminal <span class="arrow">→</span></a>
    @else
      <a href="{{ route('login') }}" class="btn-primary">Open the terminal <span class="arrow">→</span></a>
      @if(Route::has('register') && ! config('scoutedge.invite_required'))
        <a href="{{ route('register') }}" class="btn-secondary">Create an account</a>
      @endif
    @endauth
  </div>
  <div class="hero-hint">
    From the couch, mid-game · log a flag in under 30 seconds
  </div>

  <!-- App preview card -->
  <div class="preview-wrap">
    <div class="preview">
      <div class="preview-topbar">
        <div class="preview-tabs"><span class="t"></span><span class="t"></span><span class="t"></span></div>
        <div class="path">scoutedge / sample</div>
        <div class="status"><span class="d"></span>Preview</div>
      </div>
      <div class="preview-body">
        <div class="stat-card">
          <div class="lbl">
            <span>Hit Rate · 60d</span>
            <span class="delta">▲ +3.2</span>
          </div>
          <div class="big">27.4<span class="pct">%</span></div>
          <div class="foot">
            <div class="col"><div class="v">73</div><div class="k">Logged</div></div>
            <div class="col"><div class="v">58</div><div class="k">Decided</div></div>
            <div class="col pending"><div class="v">15</div><div class="k">Pending</div></div>
          </div>
        </div>
        <div class="tape-card">
          <div class="lbl"><span class="dot"></span>Recent verdicts</div>
          <div class="tape-list">
            <div class="tape-row"><span class="t">11:14</span><span class="who">Judge<span class="prop">· HR</span></span><span class="r a">0d</span></div>
            <div class="tape-row"><span class="t">09:22</span><span class="who">Carroll<span class="prop">· SB</span></span><span class="r g">HIT</span></div>
            <div class="tape-row"><span class="t">Yest</span><span class="who">Ohtani<span class="prop">· TB 3+</span></span><span class="r g">HIT</span></div>
            <div class="tape-row"><span class="t">Yest</span><span class="who">Greene<span class="prop">· H 1+</span></span><span class="r rd">MISS</span></div>
            <div class="tape-row"><span class="t">Mon</span><span class="who">Soto<span class="prop">· HR</span></span><span class="r g">HIT</span></div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- HOW IT WORKS -->
<section class="section" id="how">
  <div class="section-inner">
    <div class="section-title">
      <div class="tag">How it works</div>
      <h2>Four moves, <span class="accent">from read to record.</span></h2>
      <p>The whole instrument in one loop — designed to be run from the couch, mid-game, in about thirty seconds.</p>
    </div>

    <!-- Step indicator from reference -->
    <div class="steps-indicator">
      <div class="item"><div class="n">1</div><span>Observe</span></div>
      <div class="item active"><div class="n">2</div><span>Log</span></div>
      <div class="item"><div class="n">3</div><span>Verdict</span></div>
      <div class="item"><div class="n">4</div><span>Proof</span></div>
    </div>

    <div class="step-cards">
      <div class="step observe">
        <div class="head">
          <div class="step-pill"><span class="d"></span>Observe</div>
          <div class="num">01</div>
        </div>
        <div class="middle"><div class="glyph">01</div></div>
        <div class="body">
          <h4>You watch the game.</h4>
          <p>Something shifts — a hitter's swing, a guard's angle, a plant foot. Not a stat line, a read.</p>
        </div>
      </div>

      <div class="step log">
        <div class="head">
          <div class="step-pill"><span class="d"></span>Log</div>
          <div class="num">02</div>
        </div>
        <div class="middle"><div class="glyph">30s</div></div>
        <div class="body">
          <h4>File a flag.</h4>
          <p>Player, sport, what you saw, confidence tier, window. One thumb. Live the moment you tap File.</p>
        </div>
      </div>

      <div class="step verdict">
        <div class="head">
          <div class="step-pill"><span class="d"></span>Verdict</div>
          <div class="num">03</div>
        </div>
        <div class="middle"><div class="glyph">±</div></div>
        <div class="body">
          <h4>Window closes.</h4>
          <p>Hit or miss. That's the choice. Expired without a call resolves as a miss — like the market would.</p>
        </div>
      </div>

      <div class="step proof">
        <div class="head">
          <div class="step-pill"><span class="d"></span>Proof</div>
          <div class="num">04</div>
        </div>
        <div class="middle"><div class="glyph">%</div></div>
        <div class="body">
          <h4>The record builds.</h4>
          <p>Live math, never cached, every miss on the sheet. If the edge is real, the number says so.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- PICK CARD -->
<section class="pick-section" id="picks">
  <div class="pick-inner">
    <div class="pick-grid">
      <div class="pick-copy">
        <div class="section-title" style="text-align:left; margin-bottom: 0;">
          <div class="tag" style="margin-bottom:20px;">Subscribers</div>
        </div>
        <h3>A pick card, <span class="accent">the way it should look.</span></h3>
        <p>Every card ships with the flag it came from — the observation, the tier, the window, and the record of the same setup at the same tier.</p>
        <p>If the last five High-confidence HR flags went <em>1-of-5</em>, you'll see it. Because the ones that went 5-of-5 need it for context.</p>
        @if(! config('scoutedge.invite_required'))
        <div class="price-row">
          <span class="p">$29</span>
          <span class="u">/ month · cancel anytime</span>
        </div>
        @else
        <div class="price-row" style="opacity: 0.6;">
          <span class="u" style="font-size: 13px;">Invite-only preview · pricing shown once subscriber access opens</span>
        </div>
        @endif
      </div>

      <div class="pick-card">
        <div class="pick-card-head">
          <div class="tag"><span class="d"></span>High confidence</div>
          <div class="id">Example pick<br>Sample view</div>
        </div>
        <div class="name">Aaron Judge</div>
        <div class="team">NYY · RF · MLB</div>
        <div class="prop">
          <span class="l">To hit a home run · DraftKings</span>
          <span class="odds">+240</span>
        </div>
        <div class="note">
          <span class="k">The read · 62 chars</span>
          Barrel% up sharply last 3 games. Stadium wind out to RF 8mph. Off a lefty who's given up 3 HRs in his last 4.
        </div>
        <div class="stats">
          <div class="stat"><div class="v">2d</div><div class="k">Window</div></div>
          <div class="stat"><div class="v g">34%</div><div class="k">Tier rate</div></div>
          <div class="stat"><div class="v">n=21</div><div class="k">Sample</div></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- PRINCIPLES -->
<section class="principles" id="principles">
  <div class="principles-inner">
    <div class="section-title">
      <div class="tag">Principles</div>
      <h2>Three rules. <span class="accent">Non-negotiable.</span></h2>
      <p>The record only means something if these hold.</p>
    </div>

    <div class="principle-grid">
      <div class="principle">
        <span class="n">01</span>
        <h4>The number is never cached.</h4>
        <p>Hit rate recomputes on every page load, from every flag ever logged. No "as of Friday." No batch job.</p>
      </div>
      <div class="principle">
        <span class="n">02</span>
        <h4>Misses count. Expirations count.</h4>
        <p>Every flag permanent. No hiding a bad read. Expired without a verdict resolves as a miss — the market's rule.</p>
      </div>
      <div class="principle">
        <span class="n">03</span>
        <h4>Closing-line value on the card.</h4>
        <p>Odds when the flag opened vs. odds at close. Positive CLV leads. Hit rate lags. Both live on the card.</p>
      </div>
    </div>
  </div>
</section>

<!-- FINAL -->
<section class="final">
  <div class="eyebrow-pill">
    <span class="live-dot"></span>
    <span>Ready when you are</span>
  </div>
  <h2>File a read.<br>Watch it close.<br><span class="accent">Prove the edge.</span></h2>
  <p>Open the terminal and log your first flag in under thirty seconds.</p>
  <div class="hero-cta">
    @auth
      <a href="{{ url('/dashboard') }}" class="btn-primary">Enter the terminal <span class="arrow">→</span></a>
    @else
      <a href="{{ route('login') }}" class="btn-primary">Open the terminal <span class="arrow">→</span></a>
      @if(Route::has('register') && ! config('scoutedge.invite_required'))
        <a href="{{ route('register') }}" class="btn-secondary">Subscribe · $29/mo</a>
      @endif
    @endauth
  </div>
</section>

<!-- FOOTER -->
<footer>
  <div class="foot-inner">
    <div class="foot-left">
      <div class="wm">
        <div class="mark">
          <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M5 21 L5 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
            <path d="M5 4 L18 4 L14 7.5 L18 11 L5 11" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round"/>
            <circle class="pulse" cx="18" cy="6" r="2.2"/>
          </svg>
        </div>
        <div class="name">ScoutEdge</div>
      </div>
      <span style="color:var(--text-dim); margin-left:8px;">· v0.1 · 2026</span>
    </div>
    <div class="foot-links">
      <a href="#how">How it works</a>
      <a href="#picks">Picks</a>
      <a href="#principles">Principles</a>
      @auth
        <a href="{{ url('/dashboard') }}">Dashboard</a>
      @else
        <a href="{{ route('login') }}">Log in</a>
      @endauth
    </div>
  </div>
</footer>

</body>
</html>
