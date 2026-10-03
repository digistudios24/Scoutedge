<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#05070E">
<meta name="robots" content="noindex, nofollow">
<title>Unsubscribed — ScoutEdge</title>
<style>
    html, body {
        margin: 0;
        padding: 0;
        background: #05070E;
        color: #E6EDF3;
        font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        min-height: 100vh;
    }
    .wrap {
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 24px 16px;
    }
    .card {
        max-width: 420px;
        width: 100%;
        background: #0B111C;
        border: 1px solid #1C2635;
        border-radius: 14px;
        padding: 32px 24px;
        text-align: center;
        box-shadow: 0 10px 40px -20px rgba(0,0,0,0.6);
    }
    .pill {
        display: inline-block;
        padding: 6px 10px;
        background: rgba(94, 234, 143, 0.08);
        border: 1px solid rgba(94, 234, 143, 0.35);
        color: #5EEA8F;
        border-radius: 999px;
        font-size: 11px;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        font-weight: 600;
        margin-bottom: 16px;
    }
    h1 {
        font-size: 20px;
        line-height: 1.3;
        margin: 0 0 10px;
    }
    p {
        font-size: 14px;
        line-height: 1.6;
        color: #9BA7B4;
        margin: 0 0 16px;
    }
    .email {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        color: #E6EDF3;
    }
    a.btn {
        display: inline-block;
        margin-top: 8px;
        padding: 10px 18px;
        background: #5EEA8F;
        color: #05070E;
        text-decoration: none;
        border-radius: 8px;
        font-weight: 600;
        font-size: 14px;
    }
    a.btn:hover { background: #4CD47B; }
</style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <div class="pill">Unsubscribed</div>
        <h1>You're off the morning list.</h1>
        <p>We won't send any more daily digest emails to <span class="email">{{ $email }}</span>.</p>
        <p>Changed your mind? Email us from this address and we'll flip you back on.</p>
        <a href="{{ url('/') }}" class="btn">Back to ScoutEdge</a>
    </div>
</div>
</body>
</html>
