{{--
    Checkout cancel landing — the user bailed out of Stripe Checkout
    before completing payment. No charges, no state change, no email.
    Just a soft bounce back toward the pricing section.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Checkout cancelled · ScoutEdge</title>
    <style>
        body{font-family:system-ui,-apple-system,sans-serif;background:#0A0E1A;color:#E8EBF0;margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
        .card{max-width:460px;text-align:center}
        h1{font-size:28px;font-weight:500;letter-spacing:-.02em;margin:0 0 12px}
        p{color:#9DA5B4;margin:0 0 28px;line-height:1.6}
        a{color:#00FF87;text-decoration:none;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;letter-spacing:.04em;text-transform:uppercase}
    </style>
</head>
<body>
    <div class="card">
        <h1>No charges made.</h1>
        <p>Try again whenever.</p>
        <a href="{{ url('/#pricing') }}">Back to pricing →</a>
    </div>
</body>
</html>
