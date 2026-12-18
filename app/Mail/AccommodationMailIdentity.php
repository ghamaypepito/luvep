<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Address;

final class AccommodationMailIdentity
{
    public static function address(): Address
    {
        return new Address(config('accommodation.mail.address'), config('accommodation.mail.name'));
    }
}
