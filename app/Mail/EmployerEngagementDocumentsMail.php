<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class EmployerEngagementDocumentsMail extends Mailable
{
    public function __construct(
        public string $company,
        public string $number,
        private string $agreement,
        private string $invoice,
        public bool $signed = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Job Check engagement and invoice - '.$this->number);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.employer-engagement-documents');
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->agreement, $this->number.($this->signed ? '-engagement-signed.pdf' : '-engagement.pdf'))->withMime('application/pdf'),
            Attachment::fromData(fn () => $this->invoice, $this->number.'-invoice.pdf')->withMime('application/pdf'),
        ];
    }
}
