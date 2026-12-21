<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

class AffiliateApplication extends Model
{
    protected $fillable = ['uuid', 'name', 'email', 'phone', 'location', 'company', 'applicant_type', 'archived_at', 'consented_at', 'verified_at', 'submitted_at', 'draft_version', 'decision', 'reviewed_at', 'reviewed_by', 'user_id', 'agreement_id', 'activated_at', 'agreement_signed_at', 'portal_access_requested_at', 'portal_access_requested_by', 'portal_access_approved_by', 'portal_access_sent_at', 'portal_access_early_reason'];

    protected $attributes = ['applicant_type' => 'individual'];

    protected $casts = ['consented_at' => 'datetime', 'verified_at' => 'datetime', 'submitted_at' => 'datetime', 'draft_version' => 'integer', 'reviewed_at' => 'datetime', 'activated_at' => 'datetime',
        'agreement_signed_at' => 'datetime', 'portal_access_requested_at' => 'datetime', 'portal_access_sent_at' => 'datetime', 'archived_at' => 'datetime',
        'verification_deferred_at' => 'datetime'];

    public function canReview(): bool
    {
        return ! $this->archived_at && $this->submitted_at && ! $this->decision
            && ($this->verified_at || ($this->registered_by && $this->verification_deferred_at));
    }

    public function canDelete(): bool
    {
        return ! $this->user_id && ! $this->agreement_id && ! $this->activated_at
            && ! $this->portal_access_requested_at && $this->decision !== 'approved';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function portalAccessRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_access_requested_by');
    }

    public function portalAccessApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_access_approved_by');
    }

    public function portalAccessStatus(User $partner): ?string
    {
        if (! $this->matchesPartner($partner) || ! $this->submitted_at || $partner->is_active || $this->activated_at) {
            return null;
        }

        return $this->portal_access_requested_at ? 'requested' : 'available';
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(AgentAgreement::class);
    }

    public function hasEarlyPortalAccess(): bool
    {
        return $this->activated_at !== null && $this->portal_access_early_reason !== null;
    }

    public function status(): string
    {
        return match (true) {
            $this->archived_at !== null => 'Archived',
            $this->hasEarlyPortalAccess() && ! $this->agreement_signed_at => 'Early access granted',
            $this->activated_at !== null => 'Activated',
            $this->agreement_signed_at !== null => 'Awaiting portal approval',
            $this->decision === 'approved' => 'Awaiting signatures',
            $this->decision === 'declined' => 'Declined',
            $this->registered_by && $this->verification_deferred_at && ! $this->verified_at => 'Verification deferred · awaiting review',
            $this->verified_at !== null && $this->submitted_at === null => 'Draft',
            $this->verified_at !== null => 'Awaiting review',
            default => 'Awaiting email verification',
        };
    }

    public function matchesPartner(?User $partner): bool
    {
        return $this->verified_at && $this->decision === 'approved' && $partner && ! $partner->trashed()
            && $partner->role === 'agent' && $partner->id === $this->user_id && mb_strtolower(trim($partner->email)) === $this->email;
    }

    public function signedUrl(string $action, ?int $agreementId = null, ?DateTimeInterface $expires = null): string
    {
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute('affiliate.application.'.$action, $expires ?? now()->addDays(2),
            array_filter(['application' => $this->uuid, 'agreement' => $agreementId]), absolute: false);
    }
}
