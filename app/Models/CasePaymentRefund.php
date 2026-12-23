<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CasePaymentRefund extends Model
{
    protected $fillable = [
        'invoice_document_id', 'case_payment_id', 'ledger_payment_id', 'request_key',
        'amount_cents', 'currency', 'status', 'reason', 'approved_by', 'recorded_by',
        'refunded_on', 'transfer_reference', 'proof_path', 'evidence_key', 'email_alert_status', 'portal_alert_status',
    ];

    protected $casts = ['amount_cents' => 'integer', 'refunded_on' => 'date'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LeadDocument::class, 'invoice_document_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
