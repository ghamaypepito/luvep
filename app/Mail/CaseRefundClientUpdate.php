<?php

namespace App\Mail;

use App\Models\CaseRefundClientEmail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CaseRefundClientUpdate extends Mailable
{
    public function __construct(private CaseRefundClientEmail $update) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->update->event === 'approved' ? 'Your refund request has been approved' : 'Your refund has been sent');
    }

    public function content(): Content
    {
        $refund = $this->update->refund;

        return new Content(
            text: 'emails.case-refund-client-update',
            with: [
                'approved' => $this->update->event === 'approved',
                'amount' => $refund->currency.' '.number_format($refund->amount_cents / 100, 2),
                'transferDate' => $refund->refunded_on?->toFormattedDateString(),
                'invoiceReference' => $refund->invoice->invoice_number,
            ],
        );
    }
}
