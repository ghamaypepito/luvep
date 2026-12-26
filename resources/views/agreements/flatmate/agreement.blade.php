@extends('agreements.flatmate.layout', ['doc_title' => $title, 'revised' => $revised])

@php
    // Light placeholder helper: show the value, or a greyed hint when empty.
    $f = fn ($v, $hint = '—') => trim((string) $v) !== '' ? e($v) : '<span class="fill">'.e($hint).'</span>';

    // Money helper: format a numeric amount as 1,234.56; otherwise show raw / hint.
    $m = function ($v, $hint = '0.00') {
        $clean = str_replace([',', ' '], '', (string) $v);
        if (is_numeric($clean)) {
            return number_format((float) $clean, 2);
        }

        return trim((string) $v) !== '' ? e($v) : '<span class="fill">'.e($hint).'</span>';
    };

    // Date helper: format a date with the month spelled out (30 September 2026);
    // falls back to the raw value if it isn't parseable, or a hint when empty.
    $d = function ($v, $hint = '—') {
        $v = trim((string) $v);
        if ($v === '') {
            return '<span class="fill">'.e($hint).'</span>';
        }
        try {
            return \Illuminate\Support\Carbon::parse($v)->format('j F Y');
        } catch (\Throwable $e) {
            return e($v);
        }
    };

    $isTransient = $agreementType === 'transient_flatmate';
    $layoutVersion = $data['layout_version'] ?? null;
    $revised = $layoutVersion === \App\Models\AccommodationAgreement::LAYOUT_EXALT_2026_11;
    $termsFirst = $revised || $layoutVersion === \App\Models\AccommodationAgreement::LAYOUT_TERMS_FIRST;
    $packagesAfterHouseRules = $revised && ($data['welcome_packages_after_house_rules'] ?? false);
    $title = $revised && $agreementType === 'whole_property'
        ? 'Whole Property Tenancy Agreement'
        : ($titles[$agreementType] ?? 'Flat/House Sharing Agreement');
    $termsView = $revised ? match ($agreementType) {
        'standard_flatmate' => 'agreements.flatmate._terms_standard',
        'transient_flatmate' => 'agreements.flatmate._terms_transient',
        default => 'agreements.flatmate._terms',
    } : 'agreements.flatmate._terms';

    $t = $data['tenancy'] ?? [];
    $c = $data['costs'] ?? [];
    $revisedStandard = $revised && $agreementType === 'standard_flatmate';
    $revisedWhole = $revised && $agreementType === 'whole_property';
    $utilOption = $t['utility_option'] ?? '';
    $inclusive = $isTransient || ($revisedStandard && $utilOption == '1');
    $rentLabel = $inclusive ? 'Rent + Utilities' : 'Rent';
    $bank = $data['bank'] ?? [];
    $subtenants = $data['subtenants'] ?? [];
    // Only render the sub-tenants that actually exist — Sub-Tenant 1 (the main
    // applicant) always shows; additional blocks appear only when the client
    // listed other sub-tenants in the pre-tenancy form (solo = just Sub-Tenant 1).
    $slots = max(1, count($subtenants));
@endphp

@section('body')
    @if($termsFirst)
        @include($termsView)
        <div class="appendix">@include('agreements.flatmate._house_rules', ['showGeneralHeading' => ! ($revised && $isTransient)])</div>
    @endif
@if($packagesAfterHouseRules)
    @include('agreements.flatmate._welcome_packages')
@endif
    <div class="doc-title{{ $termsFirst ? ' appendix' : '' }}">{{ $title }}</div>
    <p class="prop-line">PROPERTY ADDRESS: <span class="val">{!! $f($data['property_address'] ?? '', '[Full property address]') !!}</span></p>
    @if($isTransient)
        <p class="note-line">Exalt Terms and Conditions and the most recent House Rules are attached as appendices.</p>
    @endif

    {{-- ---------- Main tenant (Exalt) ---------- --}}
    <h3 class="blk">Main Tenant [Exalt Property] Details</h3>
    <table class="kv">
        <tr><td class="label">Name</td><td>EXALT PROPERTY MANAGEMENT LTD</td></tr>
        <tr><td class="label">Address of service</td><td>21 Vazey Way, Hobsonville, Auckland 0618</td></tr>
        <tr><td class="label">Contact person</td><td>Exalt Property Admin — Alane Beryl Lozada</td></tr>
        <tr><td class="label">Email</td><td>exaltinfo@luvep.com</td></tr>
        <tr><td class="label">Mobile No</td><td>+64 21 227 8999 [Exalt Admin]</td></tr>
        <tr><td class="label">Other contacts (WhatsApp)</td><td>+64 27 777 5586 [Admin]</td></tr>
    </table>

    {{-- ---------- Sub-tenants ---------- --}}
    @for($i = 0; $i < $slots; $i++)
        @php $s = $subtenants[$i] ?? []; @endphp
        @if($termsFirst)<div class="avoid-break">@endif
        <div class="subt-head avoid-break">Sub-Tenant {{ $i + 1 }} Details</div>
        <table class="kv avoid-break">
            <tr>
                <td class="label">First Name</td><td>{!! $f($s['first_name'] ?? '') !!}</td>
                <td class="label">Last Name</td><td>{!! $f($s['last_name'] ?? '') !!}</td>
            </tr>
            <tr>
                <td class="label">Passport / ID Number</td><td>{!! $f($s['passport_id'] ?? '') !!}</td>
                <td class="label">Expiry Date</td><td>{!! $d($s['expiry_date'] ?? '') !!}</td>
            </tr>
            <tr><td class="label">Date of Birth</td><td colspan="3">{!! $d($s['dob'] ?? '') !!}</td></tr>
            <tr><td class="label">Current Address</td><td colspan="3">{!! $f($s['current_address'] ?? '') !!}</td></tr>
            <tr><td class="label">Email</td><td colspan="3">{!! $f($s['email'] ?? '') !!}</td></tr>
            <tr><td class="label">Mobile No / WhatsApp</td><td colspan="3">{!! $f($s['mobile'] ?? '') !!}</td></tr>
            <tr><td class="label">Visa Type</td><td colspan="3">{!! $f($s['visa_type'] ?? '') !!}</td></tr>
            @if($i === 0 && isset($s['bank_details']))
                <tr><th scope="rowgroup" colspan="4" class="label">Bank Details</th></tr>
                <tr><td class="label">Account name</td><td colspan="3">{!! $f($s['bank_details']['account_name'] ?? '') !!}</td></tr>
                <tr><td class="label">Account number</td><td colspan="3">{!! $f($s['bank_details']['account_number'] ?? '') !!}</td></tr>
            @endif
            @if($i > 0)
                <tr><td class="label">Relationship to Sub-Tenant 1</td><td colspan="3">{!! $f($s['relationship'] ?? '') !!}</td></tr>
            @endif
        </table>
        @if($termsFirst)</div>@endif
    @endfor

    {{-- ---------- Move-in details ---------- --}}
    <h2 class="section">Move-In Details</h2>
    <p>Exalt and Tenant agree that:</p>
    <p class="clause"><span class="n">1.</span> This flat/house sharing agreement shall commence on
        <strong>{!! $d($t['commence_date'] ?? '', 'DD/MM/YYYY') !!}</strong> and will last for:</p>

    <table class="grid">
        <tr><th style="width:35%">Duration of Stay</th><th>Date</th></tr>
        @if($isTransient)
            <tr><td>Confirmed Stay</td><td>{!! $f($t['term'] ?? '', '[Number of days / weeks / months]') !!} until {!! $d($t['end_date'] ?? '', 'DD/MM/YYYY') !!}</td></tr>
        @else
            <tr><td>Fixed Term</td><td>{!! $f($t['term'] ?? '', '[Number of months]') !!} until {!! $d($t['end_date'] ?? '', 'DD/MM/YYYY') !!}</td></tr>
        @endif
    </table>

    @if($isTransient || ($revised && $agreementType === 'standard_flatmate'))
        <p class="clause"><span class="n">2.</span> Tick one:</p>
        <p>
            <span class="tick">{{ empty($t['room_shared']) ? '☑' : '☐' }}</span> The room allocated to the tenant is <strong>not shared</strong> with other tenants.<br>
            <span class="tick">{{ !empty($t['room_shared']) ? '☑' : '☐' }}</span> The room allocated to the tenant <strong>is shared</strong> with other tenants, with a maximum of {!! $f($t['room_shared_max'] ?? '', '[number]') !!} other tenant(s).
        </p>
        @if($isTransient)
            <p>The tenant's confirmed accommodation period is {!! $f($t['term'] ?? '', '[number of days / weeks / months]') !!}.</p>
            <p>The agreed accommodation arrangement includes the Tenant's accommodation, rent, and the utilities specified below for the confirmed accommodation period.</p>
        @else
            <p>The Tenant’s agreed accommodation period is {!! $f($t['term'] ?? '', '[number of months]') !!}.</p>
            <p>The agreed accommodation arrangement includes the Tenant’s accommodation and the rent and utilities applicable under the selected payment option for the agreed accommodation period.</p>
        @endif
        <p><strong>Included Utilities:</strong> Power, water, internet, and gas (where applicable).</p>
    @else
        <p>The Tenant's agreed accommodation period is {!! $f($t['term'] ?? '', '[number of months]') !!}.</p>
    @endif

    <p>The agreed move-in time is {!! $f($t['move_in_time'] ?? '', '[time]') !!} on {!! $d($t['move_in_date'] ?? '', '[date]') !!}, and the agreed move-out time is {!! $f($t['move_out_time'] ?? '', '[time]') !!} on {!! $d($t['move_out_date'] ?? '', '[date]') !!}.</p>

    @if($revisedStandard && $utilOption !== '')
        <h3 class="tc-head">{{ $utilOption == '1' ? 'Version 1 — Rent + Utilities' : 'Version 2 — Tenant Pays Utilities Separately' }}</h3>
    @endif
    <h3 class="blk">Move-in Cost</h3>
    <table class="grid">
        <tr><th style="width:50%">Item</th><th>Period</th><th class="amt">Amount</th></tr>
        <tr><td>Bond{{ $inclusive ? ' (rent + utilities)' : '' }}</td><td>1 week</td><td class="amt">NZ${!! $m($c['bond'] ?? '') !!}</td></tr>
        <tr><td>Deposit{{ $inclusive ? ' (rent + utilities)' : '' }}</td><td>1 week</td><td class="amt">NZ${!! $m($c['deposit'] ?? '') !!}</td></tr>
        <tr><td>{{ $rentLabel }} in Advance</td><td>
            @if(($data['workflow_version'] ?? null) === 2)
                @if($revised && empty($c['rent_advance_from'])) Not applicable
                @else {!! $d($c['rent_advance_from'] ?? '') !!} to {!! $d($c['rent_advance_to'] ?? '') !!}
                @endif
            @elseif($isTransient)
                {!! $f($t['term'] ?? '', '[confirmed stay]') !!}
            @else
                1 week
            @endif
        </td><td class="amt">NZ${!! $m($c['rent_advance'] ?? '') !!}</td></tr>
        <tr><td>Pro-rated {{ $rentLabel }}</td><td>{!! $f($c['prorated_days'] ?? '', '[number of days]') !!}</td><td class="amt">NZ${!! $m($c['prorated_rent'] ?? '') !!}</td></tr>
        <tr class="total"><td colspan="2">Total Move-in Cost</td><td class="amt">NZ${!! $m($c['total_move_in'] ?? '') !!}</td></tr>
    </table>

    @if($isTransient)
        @if($revised)
            <p>The rent + utilities in advance and any pro-rated amount cover the confirmed accommodation period. Where the confirmed stay begins partway through Exalt’s Monday–Sunday rental week, the initial days are shown separately in the table.</p>
            <p>The bond of NZ${!! $m($c['bond'] ?? '') !!} and deposit of NZ${!! $m($c['deposit'] ?? '') !!} are calculated based on the agreed rent + utilities amount and are refundable subject to the terms and conditions of this Agreement, completion of the final inspection, and settlement of any outstanding amounts or damages.</p>
        @elseif(($data['workflow_version'] ?? null) === 2)
            <p>The advance covers the dates shown in the table. Any initial partial week is shown separately. Rent is calculated from the agreed inclusive weekly amount, with coverage limited to the tenancy end date.</p>
        @else
            <p>The rent + utilities in advance covers the confirmed accommodation period stated above. Exalt's standard rental week runs from Monday to Sunday. Where the Tenant's move-in date falls partway through the standard rental week, the applicable amount will be calculated on a pro-rated basis for the relevant number of days.</p>
        @endif
    @elseif($revisedStandard)
        @if(!empty($c['rent_advance_from']))
            <p>The {{ strtolower($rentLabel) }} in advance covers the period from {!! $d($c['rent_advance_from']) !!} to {!! $d($c['rent_advance_to']) !!}.</p>
        @endif
        <p>Where the Tenant’s move-in date falls partway through Exalt’s standard rental week, a pro-rated {{ strtolower($rentLabel) }} amount will apply for the applicable number of days. Exalt’s standard rental week runs from Monday to Sunday, and the agreed amount is payable in advance in accordance with the payment schedule stated in the Agreement.</p>
        @if($utilOption == '2')
            <h2 class="section">Utilities and Bill Payment</h2>
            <p>Utilities are not included in the rent and are payable separately by the Tenant(s).</p>
            <p>Where multiple occupants reside at the Property, the occupants are responsible for coordinating the payment and division of their utility bills between themselves.</p>
            <p>Once Exalt Property Management receives a payable utility bill for the Property, Exalt will provide the relevant bill or payment amount to the Tenant(s).</p>
            <p>The Tenant(s) must nominate one person as the Designated Bill Coordinator. The Designated Bill Coordinator will be responsible for coordinating the bill with the other occupants, collecting their individual contributions, and making one payment to Exalt Property Management for the exact total amount payable by the applicable due date.</p>
            <p>Exalt Property Management will not be responsible for calculating or collecting individual contributions from each occupant. Any disagreement between occupants regarding the division of a utility bill must be resolved between the occupants themselves.</p>
            <p>The Tenant(s) remain responsible for ensuring that the full amount payable to Exalt is received by the applicable due date, regardless of any delay or disagreement between occupants.</p>
            <p><strong>Designated Bill Coordinator:</strong> {!! $f($t['bill_coordinator'] ?? '', '[full name]') !!}</p>
        @endif
        <p>The bond of NZ${!! $m($c['bond'] ?? '') !!} and deposit of NZ${!! $m($c['deposit'] ?? '') !!} are calculated based on the agreed weekly {{ strtolower($rentLabel) }} and are refundable subject to the terms and conditions of the Agreement, completion of the final inspection, and settlement of any outstanding amounts or damages.</p>
    @else
        <p>The rent in advance covers the period from {!! $d($c['rent_advance_from'] ?? '', '[Monday, date]') !!} to {!! $d($c['rent_advance_to'] ?? '', '[Sunday, date]') !!}. Where the Tenant's move-in date falls partway through Exalt's standard rental week, a pro-rated rent amount will apply for the applicable number of days. Please note that Exalt's standard rental week runs from Monday to Sunday, and rent is payable in advance in accordance with the payment schedule stated in the Agreement.</p>
        <p>The bond and deposit are calculated based on the agreed weekly rent and are refundable subject to the terms and conditions of the Agreement, completion of the final inspection, and settlement of any outstanding amounts or damages.</p>

        <h2 class="section">Utilities and Bill Payment</h2>
        <p>Utilities are not included in the rent. The Tenant must select one of the following utility arrangements:</p>
        @if($revisedWhole)
            <p><strong>Option 1 — Exalt Manages Utilities.</strong> The Tenant authorises Exalt Property Management to manage the applicable utility bills for the Property. Once Exalt Property Management receives a payable utility bill for the Property, Exalt will provide the relevant bill or payment amount to the Tenant. The Tenant must pay the full amount payable to Exalt Property Management by the applicable due date.</p>
            <p><strong>Option 2 — Tenant Arranges Utilities Directly.</strong> The Tenant is responsible for arranging and maintaining their own utility accounts with the relevant service providers for the Property. The Tenant must arrange and pay the applicable utility costs directly to the selected providers. The Tenant is responsible for ensuring that all required utility services remain active and that all payments are made directly to the relevant providers by their applicable due dates.</p>
        @else
            <p><strong>Option 1 — Exalt Manages Utilities.</strong> The Tenant authorises Exalt Property Management to manage the applicable utility bills for the Property. Once Exalt receives a payable utility bill, Exalt will provide the relevant bill or payment amount to the Tenant, who must pay the full amount by the applicable due date.</p>
            <p><strong>Option 2 — Tenant Arranges Utilities Directly.</strong> The Tenant is responsible for arranging and maintaining their own utility accounts with the relevant providers and paying the applicable costs directly by their due dates.</p>
        @endif
        <p>Selected Utility Arrangement:<br>
            <span class="tick">{{ ($t['utility_option'] ?? '') == '1' ? '☑' : '☐' }}</span> Option 1 — Exalt Manages Utilities<br>
            <span class="tick">{{ ($t['utility_option'] ?? '') == '2' ? '☑' : '☐' }}</span> Option 2 — Tenant Arranges Utilities Directly
        </p>
    @endif

    @unless($revised && $isTransient)
    <h3 class="blk">Weekly Rent{{ $inclusive ? ' + Utilities' : '' }} Payable</h3>
    @php
        $utilAmount = $revised ? ($t['weekly_utilities_total'] ?? '') : ($t['utility_amount'] ?? '');
        $hasUtility = ! $isTransient && $utilAmount !== '' && $utilAmount !== null;
        $weeklyTotal = (float) ($t['weekly_rent'] ?? 0) + ($hasUtility ? (float) $utilAmount : 0);
    @endphp
    <table class="grid">
        <tr><th style="width:60%">Item</th><th class="amt">Amount</th></tr>
        <tr><td>Weekly Rent — payable in advance every {!! $f($t['rent_day'] ?? 'Friday', 'Friday') !!}</td><td class="amt">NZ${!! $m($t['weekly_rent'] ?? '') !!}</td></tr>
        @if($revisedStandard && $utilOption == '1')
            <tr><td>Option 1 — Rent + Utilities at NZ${!! $m($t['utility_amount'] ?? '') !!} per person, per week, payable in addition to rent</td><td class="amt">NZ${!! $m($utilAmount) !!}</td></tr>
        @elseif($revisedStandard && $utilOption == '2')
            <tr><td>Option 2 — Rent Only / Tenants Pay Actual Utility Costs</td><td class="amt">Billed separately through the Designated Bill Coordinator</td></tr>
        @elseif($revisedWhole)
            <tr><td>Option 1 — Exalt Manages Utilities</td><td>Actual utility costs payable to Exalt separately</td></tr>
            <tr><td>Option 2 — Tenant Arranges Utilities Directly</td><td>Tenant pays utility providers directly</td></tr>
        @elseif(!$revised && !$isTransient)
            <tr><td>Option 1 — Exalt Manages Utilities</td><td class="amt">{{ ($utilOption == '1' && $hasUtility) ? 'NZ$'.$m($utilAmount) : 'N/A' }}</td></tr>
            <tr><td>Option 2 — Tenant Arranges Utilities Directly</td><td class="amt">{{ ($utilOption == '2' && $hasUtility) ? 'NZ$'.$m($utilAmount) : 'N/A' }}</td></tr>
        @endif
        <tr class="total"><td>Total Weekly {{ $isTransient ? 'Expenses' : ($hasUtility ? 'Rent + Utilities' : 'Rent') }}</td><td class="amt">NZ${!! $m($weeklyTotal) !!}</td></tr>
    </table>
    <p class="callout">Weekly rent is due every {{ $t['rent_day'] ?? 'Friday' }}. The payment made each {{ $t['rent_day'] ?? 'Friday' }} is for the upcoming rental week.
        @if($revisedWhole)
            Under Option 1, applicable utility costs are payable separately from the weekly rent. An administration fee will apply for the management and processing of utility bills. The applicable utility costs and administration fee will be payable to Exalt Property Management by the stated due date.
            Under Option 2, the Tenant is responsible for arranging and paying the applicable utility providers directly. Utility payments made directly to service providers are not included in the weekly rent payable to Exalt.
        @elseif(!$revised && !$isTransient)
            Under Option 1, applicable utility costs are payable separately from the weekly rent and an administration fee applies. Under Option 2, the Tenant pays the utility providers directly.
        @endif
    </p>
    @endunless

    {{-- ---------- Bank ---------- --}}
    <h3 class="blk">Exalt Property Bank Details</h3>
    <table class="kv">
        <tr><td class="label">Account name</td><td>Exalt Property Management Limited</td></tr>
        <tr><td class="label">Account No</td><td>01-0288-0332767-00</td></tr>
        <tr><td class="label">Particular</td><td>{!! $f($bank['particular'] ?? '', '[Tenant name]') !!}</td></tr>
        <tr><td class="label">Code</td><td>{{ $revised && $isTransient ? 'RENTUTIL' : 'RENTUTIL / RENT' }}</td></tr>
        <tr><td class="label">Reference</td><td>{!! $f($bank['reference'] ?? '', '[Property name]') !!}</td></tr>
    </table>

    @if($revised && $isTransient)
        <p>The total move-in cost must be paid in full and received by Exalt Property Management at least 24 hours before the agreed move-in date, unless otherwise agreed in writing by Exalt. The accommodation and move-in arrangements will only be confirmed once the required payment has been received and cleared.</p>
    @endif

    @if(!empty($data['notes']))
        <h2 class="section">Notes / Special Conditions</h2>
        <div style="white-space:pre-wrap; overflow-wrap:anywhere;">{{ $data['notes'] }}</div>
    @endif

    {{-- ---------- Signatures (sub-tenants + Exalt Property Management) ---------- --}}
    @php $signature = $signature ?? null; $signedMeta = $signedMeta ?? null; $adminSignature = $adminSignature ?? null; $adminName = $adminName ?? null; @endphp
    @if($revised)
    @unless($packagesAfterHouseRules)
        @include('agreements.flatmate._welcome_packages')
    @endunless
        <div class="appendix">@include('agreements.flatmate._declaration', ['signature' => null, 'signedMeta' => null])</div>
    @endif
    <h2 class="section{{ $revised ? ' appendix' : '' }}">Signatures</h2>
    @if($revised)
        <p>Do not sign this agreement unless you understand and agree with everything in it. Please check the terms and conditions carefully.</p>
        <p>Exalt and the Tenant(s) sign below to confirm that they understand and agree to the Terms &amp; Conditions, House Rules, and this agreement.</p>
    @else
        <p>Do not sign this agreement unless you understand and agree with everything in it. Please check the terms and conditions carefully. Exalt and Tenant sign here to show that they agree to all the terms and conditions in the tenancy agreement.</p>
    @endif
    @if(($data['workflow_version'] ?? null) === 2)
        <table class="sign">
            @foreach(($data['signer_indexes'] ?? array_keys($subtenants)) as $index)
                @php $person = $subtenants[$index]; @endphp
                @php $tenantSignature = $data['tenant_signatures'][$index] ?? null; @endphp
                <tr><td>
                    @if($tenantSignature)
                        <img src="{{ $tenantSignature['image'] }}" alt="Tenant signature" style="max-height:48px; display:block;">
                    @endif
                    <div class="sign-line"></div>
                    @if($revised)
                        <div class="sign-cap">Sub-Tenant {{ $index + 1 }} · {{ trim(($person['first_name'] ?? '').' '.($person['last_name'] ?? '')) }}</div>
                        <div class="sign-cap">Date · {{ $tenantSignature['at'] ?? 'Awaiting signature' }}</div>
                    @else
                        <div class="sign-cap">{{ trim(($person['first_name'] ?? '').' '.($person['last_name'] ?? '')) }} · {{ $tenantSignature['at'] ?? 'Awaiting signature' }}</div>
                    @endif
                    @if($tenantSignature)<div class="sign-cap">Signed as {{ $tenantSignature['name'] }} · IP {{ $tenantSignature['ip'] }}</div>@endif
                </td></tr>
            @endforeach
        </table>
    @else
    <table class="sign">
        <tr>
            <td>
                @if($signature)
                    <img src="{{ $signature }}" alt="Signature" style="max-height:48px; display:block; margin-bottom:2px;">
                @endif
                <div class="sign-line"></div>
                <div class="sign-cap">Sub-Tenant 1 &nbsp;·&nbsp; {{ $signedMeta['signed_at'] ?? 'Date' }}</div>
            </td>
            <td><div class="sign-line"></div><div class="sign-cap">Sub-Tenant 2 &nbsp;·&nbsp; Date</div></td>
        </tr>
        <tr>
            <td><div class="sign-line"></div><div class="sign-cap">Exalt Property Management &nbsp;·&nbsp; Date</div></td>
            <td></td>
        </tr>
    </table>
    @endif

    @if($revised)
        @include('agreements.flatmate._exalt_signature')
    @endif

    @if($signedMeta)
        <div class="callout" style="margin-top:14px;">
            <strong>Electronically signed.</strong>
            Signed by {{ $signedMeta['signer_name'] }} on {{ $signedMeta['signed_at'] }}.
            @if(!empty($signedMeta['signer_ip'])) IP {{ $signedMeta['signer_ip'] }}.@endif
            This audit record is embedded in the signed document.
        </div>
    @endif

    @unless($termsFirst)
        <div class="appendix">@include('agreements.flatmate._terms')</div>
        <div class="appendix">@include('agreements.flatmate._house_rules')</div>
    @endunless
    @unless($revised)
        @include('agreements.flatmate._welcome_packages')
        {{-- Preserve the previously issued layout and signature treatment. --}}
        <div class="appendix">@include('agreements.flatmate._declaration', [
            'signature' => ($data['workflow_version'] ?? null) === 2 ? null : $signature,
            'signedMeta' => ($data['workflow_version'] ?? null) === 2 ? null : $signedMeta,
        ])</div>
        @include('agreements.flatmate._exalt_signature')
    @endunless
@endsection
