<?php

namespace App\Services\Accommodation;

class RenewalMessages
{
    public const SUBJECTS = [
        'check_in' => 'Check in about your tenancy',
        'renew' => 'Thank you for choosing to renew',
        'send_renewal_agreement' => 'Your new agreement is ready to sign',
    ];

    public static function checkIn(string $endDate): string
    {
        return "We hope you’ve enjoyed your time with us. With your current agreement coming to an end on {$endDate}, we’d love to hear whether you’d like to renew or if you’re planning to move out.";
    }

    public static function form(string $url): string
    {
        return "Thank you for letting us know you’d like to stay with us. We’re happy to have you for another term! When you have a moment, please complete the pre-tenancy form so we can prepare your new agreement.\n\n"
            ."Complete the Pre-Tenancy Form: {$url}\n\nPlease continue your regular payments. Your existing bond will carry over.";
    }

    public const AGREEMENT_BODY = "Thank you for completing the pre-tenancy form. Your new agreement is ready for you to review and sign. If you have any questions before signing, we’re happy to help.\n\nPlease review and sign the attached agreement, then reply with the signed PDF.";
}
