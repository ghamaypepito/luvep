<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email settings · LuvEP</title>
<style>
body{background:#f5f7fb;font:16px/1.55 system-ui;color:#152643;margin:0}
main{max-width:36rem;margin:8vh auto;padding:1rem}
section{background:white;border:1px solid #dce5f4;border-radius:16px;padding:1.5rem;margin:1rem 0;overflow-wrap:anywhere}
h1{letter-spacing:-.04em} h2{font-size:1.1rem;margin:0} p{color:#495f80}
a{color:#2854cb} button,.connect{display:inline-block;border:0;border-radius:8px;padding:.6rem 1rem;font:inherit;background:#315ee4;color:white;text-decoration:none;cursor:pointer}
</style>
</head>
<body><main>
<a href="/">← Back to LuvEP</a>
<h1>Email settings</h1>
@if(in_array(request('gmail'), ['failed','cancelled']))
<p role="alert">Gmail connection incomplete. Try again with your own Google account.</p>
@endif
<section><h2>Default business email</h2>
<p>{{ $sender ?: 'No business sender configured' }}</p>
HighLevel uses this address for new CRM messages where you have sending access.</section>
<section><h2>Gmail · optional</h2>
@if($gmailAddress)
<p>Connected to {{ $gmailAddress }}</p>
<form action="/portal/unified-crm/gmail/disconnect" method="POST">@csrf<button>Disconnect Gmail</button></form>
@elseif($gmailConfigured)
<p>Connect your own account to send from Gmail and sync replies to CRM emails in Activity. Your business address stays the default.</p>
<a class="connect" href="/portal/unified-crm/gmail/connect">Connect Gmail</a>
@else
<p>Gmail is unavailable. Contact your administrator.</p>
@endif
</section></main></body></html>
