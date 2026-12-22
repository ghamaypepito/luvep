<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>CRM email | Luvep Sales</title>
    <link rel="stylesheet" href="{{ asset('unified-crm/style.css') }}?v={{ filemtime(public_path('unified-crm/style.css')) }}">
</head>
<body>
    <div id="sales-email" data-contact="{{ json_encode($contact) }}" data-account="{{ json_encode($account) }}"
        data-history-url="{{ $historyUrl }}" data-lead-url="{{ $leadUrl }}"></div>
    <script defer src="{{ asset('unified-crm/sales-email.js') }}?v={{ filemtime(public_path('unified-crm/sales-email.js')) }}"></script>
</body>
</html>
