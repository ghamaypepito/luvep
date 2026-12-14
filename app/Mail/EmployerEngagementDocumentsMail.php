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
        private ?string $agreement,
        private ?string $invoice,
        public bool $signed = false,
        public bool $jobCheck = true,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function subjectLine(): string
    {
        $label = match (true) {
            $this->agreement === null => 'invoice',
            $this->invoice === null => 'engagement',
            default => 'engagement and invoice',
        };

        return ($this->jobCheck ? 'Job Check ' : 'Employer ').$label.' - '.$this->number;
    }

    public function content(): Content
    {
        return new Content(view: 'emails.employer-engagement-documents', with: [
            'hasAgreement' => $this->agreement !== null, 'hasInvoice' => $this->invoice !== null,
        ]);
    }

    public function attachments(): array
    {
        return array_values(array_filter([
            $this->agreement === null ? null : Attachment::fromData(fn () => $this->agreement, $this->number.($this->signed ? '-engagement-signed.pdf' : '-engagement.pdf'))->withMime('application/pdf'),
            $this->invoice === null ? null : Attachment::fromData(fn () => $this->invoice, $this->number.'-invoice.pdf')->withMime('application/pdf'),
        ]));
    }
}
