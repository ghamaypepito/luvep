<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaseRefundClientEmail extends Model
{
    protected $fillable = ['case_payment_refund_id', 'event', 'recipient', 'status'];

    public function refund(): BelongsTo
    {
        return $this->belongsTo(CasePaymentRefund::class, 'case_payment_refund_id');
    }
}
