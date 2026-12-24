<!doctype html>
<html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>LaraOwl email alerts</title></head>
<body style="background:#111;color:#fafafa;font:16px/1.6 system-ui;padding:24px">
<main style="max-width:440px;margin:10vh auto"><strong>LaraOwl</strong>
@if($done)
<h1>Email alerts are off</h1><p>You will no longer receive alerts for this project at this address.</p>
@else
<h1>Turn off email alerts?</h1><p>This affects only this email subscription. In-app alerts will stay on.</p>
<form method="post">@csrf<button style="background:white;border:0;padding:12px 18px;border-radius:10px;font:inherit;cursor:pointer">Unsubscribe</button></form>
@endif
</main></body></html>
