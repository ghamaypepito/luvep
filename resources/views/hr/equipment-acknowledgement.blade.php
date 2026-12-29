<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Equipment Acknowledgement EQA-{{ $issuance->id }}</title>
    <style>
        @page { margin: 34pt; }
        body { color: #162631; font: 10pt DejaVu Sans, sans-serif; margin: 0; }
        h1 { margin: 9pt 0 5pt; font-size: 20pt; }
        h2 { font-size: 12pt; margin: 15pt 0 5pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 4pt 5pt; border-bottom: 1px solid #d5dce0; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        th { width: 30%; }
        p { line-height: 1.4; margin: 6pt 0 10pt; }
        .signing-block { page-break-inside: avoid; }
        .signature { border-bottom: 1px solid #82939d; margin: 6pt 0; width: 260pt; }
        .typed { font-size: 17pt; font-style: italic; }
    </style>
</head>
<body>
    @php($snapshot = $issuance->snapshot)
    <img width="90" alt="Luvep HR" src="data:image/png;base64,{{ base64_encode(file_get_contents(public_path('images/luvep-hr-logo.png'))) }}">
    <h1>Equipment Issuance Acknowledgement</h1>
    <p>Employment Pathways Limited · HR Space<br>Record EQA-{{ $issuance->id }}</p>
    <table>
        @foreach ([
            'Employee' => $snapshot['employee'], 'Employee ID' => $snapshot['employee_number'],
            'Department' => $snapshot['department'], 'Position' => $snapshot['position'], 'Issued by' => $snapshot['issuer'],
            'Date issued' => $snapshot['date_issued'], 'Asset tag' => $snapshot['asset_tag'],
            'Equipment' => $snapshot['description'], 'Category' => $snapshot['category'],
            'Serial number' => $snapshot['serial_number'], 'Condition at issue' => $snapshot['condition'],
        ] + $issuance->details() as $label => $value)
            @if (filled($value))
                <tr><th>{{ $label }}</th><td>{!! nl2br(e($value)) !!}</td></tr>
            @endif
        @endforeach
    </table>
    <h2>Declaration</h2>
    <p>{{ $issuance->declaration }}</p>
    <p>{{ $issuance->consent }}</p>
    <div class="signing-block">
        <h2>Electronic signature</h2>
        <div class="signature">
            @if ($drawing)
                <img width="260" alt="Drawn signature" src="{{ $drawing }}">
            @else
                <div class="typed">{{ $issuance->signed_name }}</div>
            @endif
        </div>
        <p>Signed by {{ $issuance->signed_name }}<br>
            {{ $issuance->signature_method === 'drawn' ? 'Drawn signature' : 'Typed full legal name' }}<br>
            {{ $issuance->signed_at->copy()->timezone('Pacific/Auckland')->format('j F Y, g:i a T') }}
        </p>
    </div>
</body>
</html>
