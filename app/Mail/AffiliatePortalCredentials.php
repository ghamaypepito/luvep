<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class AffiliatePortalCredentials extends Mailable
{
    public function __construct(public string $instructions) {}

    public function build(): self
    {
        return $this->subject('Your EP Affiliate Partner Portal sign-in details')
            ->html('<p>'.nl2br(e($this->instructions)).'</p>');
    }
}
