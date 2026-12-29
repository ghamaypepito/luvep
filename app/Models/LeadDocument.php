<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class LeadDocument extends Model
{
    use LogsActivity;

    public const STATUS_SUBMITTED = 'Submitted';

    public const STATUS_UNDER_REVIEW = 'UnderReview';

    // The manager has reviewed the document and referred it to the Licensed
    // Immigration Adviser for verification. INTERNAL — never shown to the
    // client (mapped to "Under review" on client surfaces via clientStatus()).
    public const STATUS_CHECKED = 'Checked';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_STAFF_SHARED = 'StaffShared';

    public const FINAL_VISA_OUTCOMES = [
        'immigration.stage.approved_visa' => 'outcome:approved_visa',
        'immigration.stage.decline_visa' => 'decline',
    ];

    public function scopeSharedFinalVisaOutcome($query)
    {
        return $query->where('status', self::STATUS_STAFF_SHARED)
            ->whereIn('source_variant', array_values(self::FINAL_VISA_OUTCOMES))
            ->whereNull('checklist_key')
            ->whereNull('dependent_id');
    }

    public function scopeCurrentInvoice($query)
    {
        return $query->whereNull('notes->invoice_replaced_by')->whereNull('notes->invoice_voided_from_immigration_at')->where(fn ($q) =>
            $q->whereNull('notes->invoice_revision_of')->orWhereNotNull('notes->engagement_sent_at'));
    }

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_GENERATED = 'generated';

    protected static function booted(): void
    {
        static::created(function (self $doc) {
            $user = auth()->user();
            if (! $user || ! \App\Services\Immigration\PassportPrefillService::enabledFor($user)
                || request()?->attributes->has('user_view_actor')
                || ! \App\Services\Immigration\PassportPrefillService::isPrimaryPassport($doc)
                || ! Lead::immigrationCase()->whereKey($doc->lead_id)->exists()) {
                return;
            }
            $leadId = (int) $doc->lead_id;
            $userId = (int) $user->id;
            $documentId = (int) $doc->id;
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($leadId, $userId, $documentId) {
                try {
                    \Illuminate\Support\Facades\Cache::put(\App\Services\Immigration\PassportPrefillService::stateKey($leadId, $userId), ['status' => 'queued', 'document_id' => $documentId], now()->addMinutes(15));
                    \App\Jobs\ExtractPassportDraft::dispatch($leadId, $userId, $documentId)->delay(now()->addSeconds(5));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Passport draft could not be queued', ['document_id' => $documentId, 'exception' => get_class($e)]);
                }
            });
        });
    }

    protected $fillable = [
        'lead_id', 'dependent_id', 'request_id', 'checklist_key', 'media_file_id', 'media_target_key',
        'original_name', 'file_path', 'mime', 'size',
        'status', 'source', 'source_variant', 'note', 'notes', 'inz_form_version_id',
        'uploaded_by', 'reviewed_by', 'reviewed_at',
        'engagement_signer_id', 'client_signature_path',
        'client_signed_at', 'client_signer_name', 'client_signer_ip',
        'invoice_number',
        'invoice_total',
        'gdrive_file_id', 'gdrive_synced_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
        'client_signed_at' => 'datetime',
        'size' => 'integer',
        'notes' => 'array',
    ];

    /**
     * Client-safe status. The manager's internal "Checked" (referred to the
     * adviser) is never exposed to the client — they see "Under review" until
     * the adviser Approves or Rejects. All other statuses pass through.
     */
    public static function clientStatus(?string $status): ?string
    {
        return $status === self::STATUS_CHECKED ? self::STATUS_UNDER_REVIEW : $status;
    }

    public function isEducationAgreement(): bool
    {
        return in_array($this->checklist_key, ['agree.consultancy', 'agree.engagement_english'], true)
            && ($this->source === self::SOURCE_GENERATED || $this->status === self::STATUS_STAFF_SHARED);
    }

    public function isClientSharedWrittenAgreement(): bool
    {
        return $this->source_variant === 'engagement:written_agreement'
            && ($this->source === self::SOURCE_GENERATED || $this->status === self::STATUS_STAFF_SHARED)
            && (! isset($this->notes['engagement_pack_id']) || ! empty($this->notes['engagement_sent_at']) || $this->status === self::STATUS_STAFF_SHARED);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function request()
    {
        return $this->belongsTo(LeadDocumentRequest::class, 'request_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function proofReview()
    {
        return $this->hasOne(PaymentProofReview::class, 'document_id');
    }

    public function receivable()
    {
        return $this->hasOne(FinanceReceivable::class, 'invoice_document_id');
    }

    public function paymentRefunds()
    {
        return $this->hasMany(CasePaymentRefund::class, 'invoice_document_id');
    }

    public function invoicePayments()
    {
        return $this->hasMany(CaseFinancePayment::class, 'invoice_document_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
