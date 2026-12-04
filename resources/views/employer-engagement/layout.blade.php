<!doctype html>
<html lang="en-NZ">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 45px 54px 48px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #172234; line-height: 1.55; }
        header { padding-bottom: 14px; margin-bottom: 22px; border-bottom: 2px solid #107877; }
        header img { width: 138px; }
        h1 { font-size: 20pt; margin: 0 0 16px; }
        h2 { font-size: 11pt; margin: 20px 0 6px; }
        p { margin: 0 0 11px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 8px; text-align: left; vertical-align: top; }
        th { background: #e8f0f3; font-size: 9pt; }
        .money { white-space: nowrap; text-align: right; }
        .muted { color: #4e6173; }
        .box { border: 1px solid #ccd8dd; padding: 12px; }
        .rows td { border-bottom: 1px solid #e1e8ed; }
        .total td { border-top: 2px solid #107877; font-weight: bold; }
        .signature { margin-top: 24px; border-top: 1px solid #ccd8dd; padding-top: 10px; }
        .invoice { line-height: 1.35; }
        .invoice th, .invoice td { padding: 6px; }
    </style>
</head>
<body class="@yield('body-class')">
    <header>
        @if(!empty($logo))<img src="{{ $logo }}" alt="D Immigration Consultancy">@else<strong>D Immigration Consultancy Limited</strong>@endif
    </header>
    @if(($number ?? null) === 'Preview')<p class="muted"><strong>Preview</strong></p>@endif
    @yield('content')
</body>
</html>
