<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<style>
@page {margin:54px} body {font:11pt DejaVu Sans,sans-serif;color:#162d4d}
header {border-bottom:3px solid #345edf;padding-bottom:15px;color:#345edf;font-weight:bold}
h1 {margin:30px 0 4px;font-size:22pt} p {color:#526987} h2 {margin-top:32px;font-size:14pt}
table {width:100%;border-collapse:collapse} td,th {text-align:left;padding:10px 6px;border-bottom:1px solid #dfe6f4;word-wrap:break-word}
td:last-child,th:last-child {text-align:right} th {background:#eef3fb;font-size:9pt} aside {background:#fff2d9;padding:12px;margin:16px 0}
</style></head><body>
@php($money = fn ($n) => $n === null ? '—' : $invoice['currency'].' '.number_format($n / 100, 2))
<header>LuvEP &nbsp; / &nbsp; {{ $invoice['mock'] ? 'Sample invoice' : 'Invoice summary' }}</header>
<aside>{{ $invoice['mock'] ? 'MOCK DATA — For local testing only. Do not pay.' : 'Generated from current records. This summary is not the original tax invoice.' }}</aside>
<h1>{{ $invoice['number'] }}</h1>
<p>{{ $lead->first_name }} {{ $lead->last_name }} · {{ implode(' / ', $invoice['services']) }}</p>
<p>Issued {{ $invoice['issued'] ?? '—' }} &nbsp; · &nbsp; Due {{ $invoice['due'] ?? '—' }}</p>
<h2>{{ $invoice['name'] }}</h2>
<table><tr><td>Invoice amount</td><td>{{ $money($invoice['amount']) }}</td></tr>
<tr><td>Recorded payments</td><td>{{ $money($invoice['paid']) }}</td></tr>
<tr><th>Outstanding · {{ ucfirst($invoice['status']) }}</th><th>{{ $money($invoice['outstanding']) }}</th></tr></table>
<h2>Payment history</h2>
<table><tr><th>Date</th><th>Reference</th><th>Amount</th></tr>
@forelse($history as $item)
<tr><td>{{ $item['date'] }}</td><td>{{ $item['reference'] ?: '—' }}</td><td>{{ $item['currency'] }} {{ number_format($item['amount']/100,2) }}</td></tr>
@empty
<tr><td colspan="3">No payments recorded.</td></tr>
@endforelse
</table></body></html>
