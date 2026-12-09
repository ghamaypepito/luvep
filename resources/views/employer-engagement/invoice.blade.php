@extends('employer-engagement.layout')
@section('title', 'Employer Tax Invoice')
@section('body-class', 'invoice')
@section('content')
    <h1>Tax Invoice</h1>
    <table>
        <tr>
            <td class="box" style="width:50%"><span class="muted">To</span><br><strong>{{ $record['employer_name'] }}</strong>@if($record['role_title'])<br>Job Check for {{ $record['role_title'] }}@endif</td>
            <td class="box"><span class="muted">From</span><br><strong>D Immigration Consultancy Limited</strong><br>
                {{ $record['company']['address_1'] }}<br>{{ $record['company']['address_2'] }}<br>GST number {{ $record['company']['gst'] }}</td>
        </tr>
    </table>
    <table style="margin: 16px 0">
        <tr><th>Invoice number</th><th>Issue date</th><th>Due date</th><th class="money">Amount due</th></tr>
        <tr><td>{{ $number }}</td><td>{{ \Illuminate\Support\Carbon::parse($record['issued_date'])->format('d/m/Y') }}</td>
            <td>{{ \Illuminate\Support\Carbon::parse($record['due_date'])->format('d/m/Y') }}</td>
            <td class="money"><strong>NZD &#36;{{ number_format($record['totals']['total_cents'] / 100, 2) }}</strong></td></tr>
    </table>
    <table class="rows">
        <tr><th>Item</th><th>Description</th><th class="money">Quantity</th><th class="money">Price</th><th class="money">Amount NZD</th></tr>
        @if (isset($record['items']))
            @foreach ($record['items'] as $item)
            <tr><td colspan="2">{{ $item['description'] }}</td><td class="money">{{ $item['quantity'] }}</td>
                <td class="money">&#36;{{ number_format($item['unit_cents'] / 100, 2) }}</td>
                <td class="money">&#36;{{ number_format($item['quantity'] * $item['unit_cents'] / 100, 2) }}</td></tr>
            @endforeach
        @else
            @foreach ([
                ['Service fee', 'Consulting and service fee for the Job Check application, including eligibility assessment, document review, advice and lodgement', 'professional_fee_cents'],
                ['INZ disbursement', 'Job Check application fee', 'inz_fee_cents'],
                ['Advertisement', 'Job vacancy advertising', 'advertising_fee_cents'],
            ] as [$label, $description, $key])
            <tr><td>{{ $label }}</td><td>{{ $description }}</td><td class="money">1</td>
                <td class="money">&#36;{{ number_format($record['pricing'][$key] / 100, 2) }}</td>
                <td class="money">&#36;{{ number_format($record['pricing'][$key] / 100, 2) }}</td></tr>
            @endforeach
        @endif
        <tr><td colspan="4" class="money">Subtotal</td><td class="money">&#36;{{ number_format($record['totals']['subtotal_cents'] / 100, 2) }}</td></tr>
        <tr><td colspan="4" class="money">GST</td><td class="money">&#36;{{ number_format($record['totals']['gst_cents'] / 100, 2) }}</td></tr>
        <tr class="total"><td colspan="4" class="money">Total due</td><td class="money">&#36;{{ number_format($record['totals']['total_cents'] / 100, 2) }}</td></tr>
    </table>
    <h2>Payment details</h2>
    <p>Account name {{ $record['bank']['account_name'] }}<br>
        Account number {{ $record['bank']['account_number'] }}<br>
        {{ $record['bank']['bank_name'] }} · SWIFT {{ $record['bank']['swift'] }}<br>
        {{ $record['bank']['bank_address'] }}</p>
    <p class="muted">Fees and disbursements are payable in advance. Please use the invoice number as the payment reference. For overseas transfers, bank charges are payable by the sender.</p>
@endsection
