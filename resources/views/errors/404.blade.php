@extends('errors.layout')

@section('code', '404')
@if ($agreementLinkUnavailable ?? false)
    @section('eyebrow', 'Exalt tenancy agreement')
    @section('title', 'This signing link is unavailable')
    @section('message', 'Open the latest signing email for your agreement. If it still does not open or you did not receive it, contact Exalt Property Management and ask them to resend your signing invitation.')
@else
    @section('eyebrow', 'Page not found')
    @section('title', 'We can\'t find that page.')
    @section('message', 'The page you were looking for has moved, expired, or never existed. Head back to the homepage or browse our services from the menu.')
@endif
