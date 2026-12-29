<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};

class PrivateCaseVif extends Mailable
{
    public function __construct(public string $formUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Complete your Visa Information Form');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.private-case-vif');
    }
}
