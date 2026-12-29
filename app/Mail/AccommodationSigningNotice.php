<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AccommodationSigningNotice extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $agreementId) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: AccommodationMailIdentity::address(),
            replyTo: [AccommodationMailIdentity::replyAddress()],
            subject: 'Exalt tenancy signing invitation queued',
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.accommodation-signing-notice', with: [
            'agreementsUrl' => rtrim(config('app.url'), '/').route('portal.accommodation.forms.agreements', absolute: false),
        ]);
    }
}
