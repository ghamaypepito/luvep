<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Address;

final class AccommodationMailIdentity
{
    public static function address(): Address
    {
        return new Address(config('mail.from.address'), config('mail.from.name'));
    }

    public static function replyAddress(): Address
    {
        return new Address(config('services.contact.reply_to') ?: self::address()->address);
    }

    public static function staffCopy(): string
    {
        return strtolower(trim((string) config('accommodation.mail.staff_copy')));
    }
}
