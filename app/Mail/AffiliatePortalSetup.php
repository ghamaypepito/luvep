<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class AffiliatePortalSetup extends Mailable
{
    public function __construct(public string $loginEmail, public string $setupUrl) {}

    public function build(): self
    {
        return $this->subject('Set up your EP Affiliate Partner Portal access')->html(
            '<p>Your EP Affiliate Partner Portal access is approved.</p>'
            .'<p>Sign-in email: '.e($this->loginEmail).'</p>'
            .'<p><a href="'.e($this->setupUrl).'">Set your password</a></p>'
            .'<p>This private link expires in '.(int) config('auth.passwords.users.expire').' minutes and can be used once. '
            .'After setting your password, sign in to the EP Affiliate Partner Portal.</p>'
        );
    }
}
