<p>Hello {{ $company }},</p>
@if($hasAgreement && $hasInvoice)
    <p>Your {{ $jobCheck ? 'Job Check ' : '' }}Letter of Engagement and invoice {{ $number }} are attached.</p>
@elseif($hasAgreement)
    <p>Your {{ $jobCheck ? 'Job Check ' : '' }}Letter of Engagement {{ $number }} is attached.</p>
@else
    <p>Your {{ $jobCheck ? 'Job Check ' : '' }}invoice {{ $number }} is attached.</p>
@endif
@if($signed)
    <p>You can also download your signed agreement from the <a href="{{ route('login') }}">Employer Portal</a>.</p>
@elseif($hasAgreement)
    <p>Please sign in to the <a href="{{ route('login') }}">Employer Portal</a> to review and sign your agreement. You can download the signed copy there.</p>
@endif
<p>Kind regards,<br>D Immigration Consultancy Limited</p>
