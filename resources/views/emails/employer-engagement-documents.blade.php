<p>Hello {{ $company }},</p>
<p>Your Job Check Letter of Engagement and invoice {{ $number }} are attached.</p>
@if($signed)
    <p>You can also download your signed agreement from the <a href="{{ route('login') }}">Employer Portal</a>.</p>
@else
    <p>Please sign in to the <a href="{{ route('login') }}">Employer Portal</a> to review and sign your agreement. You can download the signed copy there.</p>
@endif
<p>Kind regards,<br>D Immigration Consultancy Limited</p>
