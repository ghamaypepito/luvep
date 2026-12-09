@extends('employer-engagement.layout')
@section('title', 'Employer Letter of Engagement')
@section('content')
    <p>{{ \Illuminate\Support\Carbon::parse($record['issued_date'])->format('j F Y') }}</p>
    <h1>Letter of Engagement</h1>
    <p><strong>{{ $record['employer_name'] }}</strong>@if($record['role_title'])<br>Job Check for {{ $record['role_title'] }}@endif</p>
    <p>This letter is to confirm our understanding of the terms of our engagement and the nature and extent of the services we will provide. The terms recorded in this letter will remain in place until varied by us in writing to you, or until cancelled by either of us in writing to the other.</p>
    <h2>Services</h2>
    <p><strong>Consulting fee of NZD &#36;{{ number_format($record['pricing']['professional_fee_cents'] / 100, 2) }}{{ $record['pricing']['include_gst'] ? ' plus GST' : '' }} per Job Check application</strong></p>
    <p>On the basis of information you provided, we will provide the following services on your behalf.</p>
    <ol type="A">
        <li>Advice on what information is required for Immigration New Zealand to assess the application.</li>
        <li>We will work with you to gather necessary information and assess whether it meets Immigration New Zealand’s requirements.</li>
        <li>Liaising with you and Immigration New Zealand to obtain approval from Immigration New Zealand.</li>
    </ol>
    <p>Please sign this letter in the Employer Portal to confirm that you agree with the above terms. The terms recorded in this letter will be effective for this and all future engagements that are similar in nature unless we advise you of any change in our arrangements.</p>
    <p>Yours sincerely,</p>
    <p><strong>{{ $record['adviser_name'] }}</strong><br>Licensed Immigration Adviser<br>IAA no. {{ $record['adviser_licence'] }}</p>
    <div class="signature">
        <strong>Acknowledged by the employer</strong>
        <p>{{ $record['employer_name'] }}<br>The signed copy includes the authorised representative’s signature and signing details.</p>
    </div>
@endsection
