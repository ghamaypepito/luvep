<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImmigrationJobCheck extends Model
{
    public const STAGES = [
        'intake' => 'Intake and onboarding',
        'advertising' => 'Advertising',
        'lmt_review' => 'Labour market review',
        'submitted' => 'Submitted to INZ',
        'approved' => 'Approved',
        'declined' => 'Declined',
        'withdrawn' => 'Withdrawn',
    ];

    protected $fillable = ['employer_id', 'assigned_to', 'created_by', 'role_title', 'stage', 'details', 'engagement_pricing'];

    protected function casts(): array
    {
        return ['details' => 'array', 'engagement_pricing' => 'array'];
    }

    public function engagementTotals(): ?array
    {
        if (! $this->engagement_pricing) {
            return null;
        }

        return self::calculateEngagementTotals($this->engagement_pricing);
    }

    public static function calculateEngagementTotals(array $pricing): array
    {
        $subtotal = $pricing['professional_fee_cents'] + $pricing['inz_fee_cents'] + $pricing['advertising_fee_cents'];
        $gst = $pricing['include_gst'] ? (int) round($pricing['professional_fee_cents'] * VisaType::GST_RATE) : 0;

        return ['subtotal_cents' => $subtotal, 'gst_cents' => $gst, 'total_cents' => $subtotal + $gst];
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(ImmigrationEmployer::class);
    }

    public function engagements(): HasMany
    {
        return $this->hasMany(ImmigrationEmployerEngagement::class, 'job_check_id');
    }

    public function documentDrafts(): HasMany
    {
        return $this->hasMany(ImmigrationEmployerDocumentDraft::class, 'job_check_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
