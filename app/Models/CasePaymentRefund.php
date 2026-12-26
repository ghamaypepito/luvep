<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CasePaymentRefund extends Model
{
    public const REQUESTED = 'requested';

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const DECLINED = 'declined';

    public const RESERVED = [self::REQUESTED, self::PENDING, self::COMPLETED];

    protected $fillable = [
        'invoice_document_id', 'case_payment_id', 'ledger_payment_id', 'request_key',
        'amount_cents', 'currency', 'status', 'reason', 'requested_by', 'approved_by', 'approved_at', 'recorded_by',
        'declined_by', 'declined_at', 'decline_reason',
        'refunded_on', 'transfer_reference', 'proof_path', 'evidence_key', 'email_alert_status', 'portal_alert_status',
    ];

    protected $casts = ['amount_cents' => 'integer', 'refunded_on' => 'date', 'approved_at' => 'datetime', 'declined_at' => 'datetime'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LeadDocument::class, 'invoice_document_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decliner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declined_by');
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
