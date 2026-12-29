<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A generated Exalt flat/house-sharing agreement. Built from a pre-tenancy
 * submission (general PreTenancyForm or onboarding EoiSubmission), rendered
 * from a Blade template and stored as a PDF on the private disk.
 */
class AccommodationAgreement extends Model
{
    public const TYPES = [
        'whole_property' => 'Whole-Property House',
        'transient_flatmate' => 'Transient Flatmate — Short-Term',
        'standard_flatmate' => 'Standard Flatmate — Long-Term',
    ];

    public const LAYOUT_TERMS_FIRST = 'terms_first';

    public const LAYOUT_EXALT_2026_11 = 'exalt_2026_11';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';       // emailed a signing link

    public const STATUS_VIEWED = 'viewed';   // client opened the signing page

    public const STATUS_SIGNED = 'signed';

    protected $fillable = [
        'agreement_type', 'pre_tenancy_form_id', 'eoi_submission_id', 'property_id', 'tenant_id',
        'client_name', 'property_address', 'data', 'status',
        'pdf_path', 'signing_token', 'signed_pdf_path', 'signer_name',
        'signature_data', 'signer_ip', 'signer_user_agent',
        'sent_at', 'viewed_at', 'signed_at', 'created_by',
    ];

    protected $casts = [
        'data' => 'array',
        'sent_at' => 'datetime',
        'viewed_at' => 'datetime',
        'signed_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function hasIndividualSigners(): bool
    {
        return isset($this->data['signer_indexes']);
    }

    public function signerProgress(): array
    {
        if (($this->data['workflow_version'] ?? null) !== 2) {
            return [];
        }

        return array_map(function (int $index) {
            $person = $this->data['subtenants'][$index];

            return [
                'index' => $index,
                'name' => trim($person['first_name'].' '.($person['last_name'] ?? '')),
                'signed' => isset($this->data['tenant_signatures'][$index]),
            ];
        }, $this->data['signer_indexes'] ?? array_keys($this->data['subtenants'] ?? []));
    }

    public function signingCredential(?int $index = null): ?string
    {
        if (! $this->signing_token || ! $this->hasIndividualSigners()) {
            return $this->signing_token;
        }

        $index ??= $this->data['signer_indexes'][0] ?? null;
        if (! in_array($index, $this->data['signer_indexes'], true)) {
            return null;
        }

        // Bind each link to one signer and revision without exposing the agreement secret.
        $prefix = $this->id.'.'.$index;

        return $prefix.'.'.hash_hmac('sha256', $prefix, $this->signing_token);
    }

    public function signingUrl(?int $index = null): ?string
    {
        $credential = $this->signingCredential($index);

        return $credential ? rtrim(config('app.url'), '/').route('agreement.sign.show', $credential, absolute: false) : null;
    }

    public static function resolveSigningCredential(string $token, bool $lock = false): array
    {
        $query = static::query();
        if ($lock) {
            $query->lockForUpdate();
        }
        if (preg_match('/^([1-9][0-9]{0,18})\.([0-9])\.[a-f0-9]{64}$/D', $token, $match)) {
            $agreement = $query->findOrFail($match[1]);
            $index = (int) $match[2];
            $expected = $agreement->hasIndividualSigners() ? $agreement->signingCredential($index) : null;
            abort_unless($expected && hash_equals($expected, $token), 404);

            return [$agreement, $index];
        }

        $agreement = $query->where('signing_token', $token)->firstOrFail();
        abort_if($agreement->hasIndividualSigners(), 404);

        return [$agreement, null];
    }

    public function legacySigningRecipient(): ?string
    {
        return data_get($this->data, 'recipient_email')
            ?? $this->eoiSubmission?->email
            ?? $this->preTenancyForm?->email;
    }

    public function canSendSigningLinks(): bool
    {
        return ! $this->archived_at && ! $this->signed_at
            && in_array($this->status, [self::STATUS_SENT, self::STATUS_VIEWED], true);
    }

    public function canRevise(): bool
    {
        return ! $this->archived_at && ! $this->signed_at && ! $this->tenant_id
            && ($this->pre_tenancy_form_id || $this->eoi_submission_id)
            && in_array($this->status, [self::STATUS_SENT, self::STATUS_VIEWED], true);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(AccommodationAgreementEmail::class);
    }

    public function preTenancyForm()
    {
        return $this->belongsTo(PreTenancyForm::class);
    }

    public function eoiSubmission()
    {
        return $this->belongsTo(EoiSubmission::class);
    }

    public function tenant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->agreement_type] ?? $this->agreement_type;
    }

    public function canDeleteFromGeneratedList(): bool
    {
        return $this->archived_at === null
            && in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SENT, self::STATUS_VIEWED, 'generated'], true)
            && $this->tenant_id === null
            && $this->signed_at === null
            && empty($this->signed_pdf_path)
            && empty($this->signature_data)
            && empty($this->data['tenant_signatures'])
            && empty($this->data['revisions']);
    }
}
