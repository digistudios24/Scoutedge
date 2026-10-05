{{--
    Post-checkout success landing.

    Shown the instant Stripe redirects back from Checkout. The actual
    row-flip (subscriptions table + role gate) happens via the webhook
    at /stripe/webhook — not here — so this view is just the UX bridge
    that gets the user into /pick while that lands server-side.

    3-second meta-refresh to /pick; manual link as a fallback.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="3;url={{ route('pick.today') }}">
    <title>Welcome aboard · ScoutEdge</title>
    <style>
        body{font-family:system-ui,-apple-system,sans-serif;background:#0A0E1A;color:#E8EBF0;margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
        .card{max-width:460px;text-align:center}
        .mark{font-size:48px;line-height:1;margin-bottom:16px}
        h1{font-size:28px;font-weight:500;letter-spacing:-.02em;margin:0 0 12px}
        p{color:#9DA5B4;margin:0 0 28px;line-height:1.6}
        a{color:#00FF87;text-decoration:none;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;letter-spacing:.04em;text-transform:uppercase}
    </style>
</head>
<body>
    <div class="card">
        <div class="mark">✓</div>
        <h1>Welcome aboard.</h1>
        <p>Your first pick card is live. Taking you there now.</p>
        <a href="{{ route('pick.today') }}">Open the pick card →</a>
    </div>
</body>
</html>
