<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImmigrationEmployerEngagement extends Model
{
    protected $fillable = [
        'issued_by', 'signed_by', 'snapshot', 'agreement_document_id',
        'invoice_document_id', 'signed_document_id', 'signed_at', 'agreement_sha256',
    ];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'signed_at' => 'datetime'];
    }

    public function summary(): array
    {
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoiceNumber(),
            'agreement_document_id' => $this->agreement_document_id,
            'invoice_document_id' => $this->invoice_document_id,
            'signed_document_id' => $this->signed_document_id,
            'issued_date' => $this->snapshot['issued_date'],
            'signed_at' => $this->signed_at?->toIso8601String(),
        ];
    }

    public function invoiceNumber(): string
    {
        // Use a separate number series from individual client invoices.
        return 'EMP-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
