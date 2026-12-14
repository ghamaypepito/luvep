<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImmigrationEmployer extends Model
{
    public const INITIAL_STAGE = 'for_assessment';

    public const PRIORITIES = [
        'urgent' => 'Urgent', 'high' => 'High', 'medium' => 'Medium',
        'low' => 'Low', 'done' => 'Done',
    ];

    public const STAGES = [
        self::INITIAL_STAGE => 'For Assessment',
        'endorsed' => 'Endorsed',
        'engagement_invoice_sent' => 'Engagement & Invoice Sent',
        'engagement_signed' => 'Engagement Signed',
        'invoice_paid' => 'Invoice Paid',
        'request_to_lodge' => 'Request to Lodge',
        'job_check_lodged' => 'Job Check Lodged',
        'request_for_information' => 'Request for Information',
        'approved_job_check' => 'Approved Job Check',
        'declined_job_check' => 'Declined Job Check',
        'withdrawn' => 'Withdrawn',
    ];

    public const LEGACY_STAGES = [
        'onboarding' => 'Onboarding',
        'accreditation' => 'Accreditation in progress',
        'accredited' => 'Accredited',
        'inactive' => 'Inactive',
    ];

    public static function stageOptions(?string $current = null): array
    {
        return self::STAGES + array_intersect_key(self::LEGACY_STAGES, [$current => true]);
    }

    protected $fillable = [
        'legal_name', 'trading_name', 'employer_identifier', 'business_activity',
        'accreditation_type', 'accreditation_expires_on', 'approved_positions',
        'contact_name', 'contact_email', 'stage', 'internal_notes', 'priority',
    ];

    protected function casts(): array
    {
        return ['accreditation_expires_on' => 'date:Y-m-d', 'archived_at' => 'datetime'];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_to');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function jobChecks(): HasMany
    {
        return $this->hasMany(ImmigrationJobCheck::class, 'employer_id');
    }

    public function documentDrafts(): HasMany
    {
        return $this->hasMany(ImmigrationEmployerDocumentDraft::class, 'employer_id');
    }

    public function engagements(): HasMany
    {
        return $this->hasMany(ImmigrationEmployerEngagement::class, 'employer_id');
    }

    public function portalAccount(): HasOne
    {
        return $this->hasOne(User::class, 'immigration_employer_id');
    }
}
