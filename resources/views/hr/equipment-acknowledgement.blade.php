<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Equipment Acknowledgement EQA-{{ $issuance->id }}</title>
    <style>
        body { color: #162631; font: 11pt DejaVu Sans, sans-serif; margin: 24pt; }
        h1 { margin-bottom: 6pt; font-size: 21pt; }
        h2 { font-size: 13pt; margin-top: 20pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 6pt; border-bottom: 1px solid #d5dce0; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        th { width: 30%; }
        p { line-height: 1.5; }
        .signature { border-bottom: 1px solid #82939d; margin: 12pt 0; width: 285pt; }
        .typed { font-size: 20pt; font-style: italic; }
    </style>
</head>
<body>
    @php($snapshot = $issuance->snapshot)
    <img width="106" alt="Luvep HR" src="data:image/png;base64,{{ base64_encode(file_get_contents(public_path('images/luvep-hr-logo.png'))) }}">
    <h1>Equipment Issuance Acknowledgement</h1>
    <p>Record EQA-{{ $issuance->id }} · HR Space</p>
    <table>
        @foreach ([
            'Employee' => $snapshot['employee'], 'Employee ID' => $snapshot['employee_number'],
            'Department' => $snapshot['department'], 'Position' => $snapshot['position'], 'Issued by' => $snapshot['issuer'],
            'Date issued' => $snapshot['date_issued'], 'Asset tag' => $snapshot['asset_tag'],
            'Equipment' => $snapshot['description'], 'Category' => $snapshot['category'],
            'Make' => $snapshot['details']['make'] ?? null, 'Model' => $snapshot['details']['model'] ?? null,
            'Serial number' => $snapshot['serial_number'], 'Condition at issue' => $snapshot['condition'],
            'Accessories' => $snapshot['details']['accessories'] ?? null, 'Notes' => $snapshot['details']['notes'] ?? null,
            'Expected return' => $snapshot['details']['expected_return'] ?? null,
        ] as $label => $value)
            @if (filled($value))
                <tr><th>{{ $label }}</th><td>{!! nl2br(e($value)) !!}</td></tr>
            @endif
        @endforeach
    </table>
    <h2>Declaration</h2>
    <p>{{ $issuance->declaration }}</p>
    <p>{{ $issuance->consent }}</p>
    <h2>Electronic signature</h2>
    <div class="signature">
        @if ($drawing)
            <img width="285" alt="Drawn signature" src="{{ $drawing }}">
        @else
            <div class="typed">{{ $issuance->signed_name }}</div>
        @endif
    </div>
    <p>Signed by {{ $issuance->signed_name }}<br>
        {{ $issuance->signature_method === 'drawn' ? 'Drawn signature' : 'Typed full legal name' }}<br>
        {{ $issuance->signed_at->copy()->timezone('Pacific/Auckland')->format('j F Y, g:i a T') }}
    </p>
</body>
</html>
