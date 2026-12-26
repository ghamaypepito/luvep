<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Unified CRM | Luvep</title>
    <link rel="stylesheet" href="{{ asset('unified-crm/style.css') }}?v={{ filemtime(public_path('unified-crm/style.css')) }}">
</head>
<body style="margin: 0">
    <div id="root" data-admin-home="{{ $adminHome }}" data-demo-enabled="{{ app()->environment('local') ? 1 : 0 }}" data-mode="{{ app()->environment('local') && request('mode') === 'demo' ? 'demo' : 'connected' }}"></div>
    <script defer src="{{ asset('unified-crm/app.js') }}?v={{ filemtime(public_path('unified-crm/app.js')) }}"></script>
</body>
</html>
