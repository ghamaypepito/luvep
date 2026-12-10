@extends('employer-engagement.layout')
@section('title', 'Employer Agreement Signature')
@section('content')
    <h1>Employer agreement signature</h1>
    <p>I agree to the terms of the preceding Letter of Engagement and confirm that I am authorised to sign for {{ $company }}.</p>
    <p><strong>Employer</strong> {{ $company }}<br>
        <strong>Engagement reference</strong> {{ $number }}<br>
        <strong>Signed by</strong> {{ $name }}<br>
        <strong>Position</strong> {{ $title }}<br>
        <strong>Signed on</strong> {{ $signedAt }}</p>
    <div class="signature"><img src="{{ $signature }}" alt="Employer signature" style="max-width: 240px; max-height: 120px;"></div>
    <p class="muted" style="font-size: 8pt;">Issued agreement SHA-256<br>{{ $hash }}</p>
@endsection
