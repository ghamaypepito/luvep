<?php

namespace App\Mail;

use App\Models\CasePaymentRefund;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CaseRefundRequestedMail extends Mailable
{
    public function __construct(private CasePaymentRefund $refund, private string $caseReference, private string $caseUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Refund request submitted — '.$this->caseReference);
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.case-refund-requested',
            with: [
                'caseReference' => $this->caseReference,
                'invoiceReference' => $this->refund->invoice->invoice_number ?: 'Invoice #'.$this->refund->invoice_document_id,
                'amount' => $this->refund->currency.' '.number_format($this->refund->amount_cents / 100, 2),
                'reason' => $this->refund->reason,
                'requestedBy' => ($this->refund->requester ?? $this->refund->approver)?->name ?: 'Former staff member',
                'requestedOn' => $this->refund->created_at->toDateString(),
                'caseUrl' => $this->caseUrl,
            ],
        );
    }
}
