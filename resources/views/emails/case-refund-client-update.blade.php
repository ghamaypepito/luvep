Hello,

@if ($approved)
Your refund request for {{ $amount }} has been approved. We’ll email you when the transfer has been recorded.
@else
Your refund of {{ $amount }} was sent on {{ $transferDate }}.
@endif

@if ($invoiceReference)
Invoice reference: {{ $invoiceReference }}
@endif

Ngā mihi,
Luv, eP.
