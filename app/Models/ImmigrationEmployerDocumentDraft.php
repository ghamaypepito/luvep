<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImmigrationEmployerDocumentDraft extends Model
{
    protected $fillable = ['kind', 'settings', 'snapshot', 'revision', 'invoice_document_id', 'sent_at'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'snapshot' => 'array', 'sent_at' => 'datetime'];
    }

    public function jobCheck(): BelongsTo
    {
        return $this->belongsTo(ImmigrationJobCheck::class, 'job_check_id');
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(ImmigrationEmployer::class, 'employer_id');
    }

    public function invoiceNumber(): string
    {
        return 'EINV-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
