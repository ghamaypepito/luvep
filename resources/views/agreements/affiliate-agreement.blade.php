@php
    $preview = $preview ?? false;
    $interim = str_starts_with($template, 'interim-');
    $corporate = $template === \App\Services\AffiliateAgreementTemplates::CORPORATE;
    $label = \App\Services\AffiliateAgreementTemplates::OPTIONS[$template];
    $logo = $preview ? asset('images/ep-logo.png') : public_path('images/ep-logo.png');
    $field = function (string $key) use ($fields, $guides, $preview): string {
        $value = $fields[$key] ?? '';
        if ($key === 'commission_and_payment' && $value !== '') {
            return implode('', array_map(fn ($line) => '<p>'.e($line).'</p>', preg_split('/\R/', $value, -1, PREG_SPLIT_NO_EMPTY)));
        }

        $shown = $value !== '' ? e($value) : ($preview ? '<span class="guide">['.e($guides[$key]).']</span>' : '________________');
        return '<!--affiliate-field:'.$key.'-->'.$shown.'<!--/affiliate-field:'.$key.'-->';
    };
    $body = view('agreements.affiliate.'.$template)->render();
    $body = preg_replace_callback('/\[\[([a-z0-9_]+)\]\]/', fn ($match) => $field($match[1]), $body);
    [$clauses, $schedule] = array_pad(explode('<!--execution-->', $body, 2), 2, '');
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $label }}</title>
<style>
    @page { margin: {{ $interim ? '13mm 16mm' : '21mm 19mm' }}; }
    body { font: 10pt/1.34 "DejaVu Sans", sans-serif; color: #161c20; }
    body.preview { max-width: 750px; margin: auto; padding: 25px 34px; }
    .interim { font-size: 8.5pt; line-height: 1.16; }
    header { text-align: center; border-bottom: 1px solid #42633e; margin-bottom: 12px; padding-bottom: 10px; }
    header img { height: 48px; }
    .interim header img { height: 36px; }
    h1 { font-size: 17pt; color: #173519; margin: 7px 0 0; }
    .subtitle { margin: 4px 0 0; color: #4d5950; text-align: center; }
    h2 { font-size: 11pt; margin: 12px 0 4px; page-break-after: avoid; }
    .interim h2 { font-size: 9pt; margin: 5px 0 3px; }
    p { margin: 4px 0 6px; overflow-wrap: break-word; }
    ol { padding-left: 22px; margin: 4px 0 8px; }
    li { margin: 3px 0; }
    table { width: 100%; border-collapse: collapse; margin: 7px 0; table-layout: fixed; }
    td, th { border: 1px solid #a7b4a6; padding: 5px 7px; text-align: left; vertical-align: top; overflow-wrap: break-word; }
    th { background: #eaf0e8; }
    tr, .execution { page-break-inside: avoid; }
    .interim p { margin: 2px 0 3px; }
    .interim td, .interim th { padding: 3px 5px; }
    .interim header { margin-bottom: 8px; padding-bottom: 6px; }
    .interim.print header { min-height: 30px; }
    .interim.print header img { float: left; height: 28px; }
    .interim.print h1 { font-size: 14pt; margin-top: 0; }
    .print .schedule { page-break-before: always; }
    .guide { color: #657068; font-style: italic; }
    .signature { min-height: 26px; margin: 8px 0 5px; border-bottom: 1px solid #69746b; }
</style>
</head>
<body class="{{ $interim ? 'interim' : '' }}{{ $preview ? ' preview' : ' print' }}">
<header>
    <img src="{{ $logo }}" alt="ePways">
    <h1>{{ $label }}</h1>
    @if ($template === 'affiliate-ph' || $corporate)
        <p class="subtitle">Student Referral and Enrolment Services — New Zealand &amp; Australia</p>
    @elseif ($template === 'affiliate-india')
        <p class="subtitle">International Student and Visa Client Referral</p>
    @endif
</header>
{!! $clauses !!}
<div class="execution">
    <h2>{{ $template === 'affiliate-india' ? '12. Signature Page' : 'Signatures' }}</h2>
    @if ($template === 'affiliate-ph' || $corporate)
        <p>IN WITNESS WHEREOF, the Parties have executed this Agreement as of the Effective Date.</p>
    @endif
    <table>
        <thead><tr><th scope="col">For ePways (Employment Pathways Limited)</th><th scope="col">@if ($corporate)For the Affiliate Partner ({!! $field('corporate_name') !!})@else Affiliate Partner @endif</th></tr></thead>
        <tbody><tr>
            <td>
                <div class="signature">Signature <!--affiliate-signature:company--><!--/affiliate-signature:company--></div>
                <p>Name: {!! $field('company_signatory') !!}</p>
                @unless ($interim)<p>Designation: {!! $field('company_title') !!}</p>@endunless
                <p>Date: <!--affiliate-date:company-->{!! $field('company_date') !!}<!--/affiliate-date:company--></p>
            </td>
            <td>
                <div class="signature">Signature <!--affiliate-signature:agent--><!--/affiliate-signature:agent--></div>
                <p>Name: {!! $field($corporate ? 'corporate_representative' : 'agent_full_name') !!}</p>
                @unless ($interim)<p>Designation: {!! $field('agent_title') !!}</p>@endunless
                <p>Date: <!--affiliate-date:agent-->{!! $field('agent_date') !!}<!--/affiliate-date:agent--></p>
            </td>
        </tr></tbody>
    </table>
</div>
@if ($schedule !== '')
    <div class="schedule">{!! $schedule !!}</div>
@endif
</body>
</html>
