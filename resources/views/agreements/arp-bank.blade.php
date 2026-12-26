@foreach ([
    'bank_account_holder' => 'Account holder name',
    'bank_account_name' => 'Account name',
    'bank_account_currency' => 'Account currency',
    'bank_iban' => 'IBAN',
    'bank_swift' => 'BIC/SWIFT',
    'bank_account_number' => 'Account number',
    'bank_routing_code' => 'Routing code',
] as $key => $label)
    <div class="row"><span class="label">{{ $label }}:</span> <strong>{{ $arp_bank[$key] }}</strong></div>
@endforeach
