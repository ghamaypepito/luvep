<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccommodationMoveOut extends Model
{
    public const AUTOMATION_SETTING = 'accommodation_move_out_automatic_email';

    public const STAGES = [
        'check_in' => 'Renewal or Move-Out Check-In',
        'decision' => 'Renewal Requested / Move-Out Confirmed',
        'reminded' => 'One-Week Move-Out Reminder Sent',
        'inspected' => 'Room Inspection Completed',
        'feedback' => 'Inspection Feedback Sent',
        'statement' => 'Bond Refund Statement Sent',
        'refunded' => 'Bond Refund Processed',
    ];

    public const PATHWAYS = [
        'renewal' => [
            'pre_tenancy_form' => 'Send pre-tenancy form',
            'agreement' => 'Send agreement',
            'signed_agreement' => 'Send fully signed agreement',
        ],
        'move_out' => [
            'move_information' => 'Send move-out information',
            'one_week_reminder' => 'Send 1-week move-out reminder',
            'room_inspection' => 'Room inspection',
            'inspection_feedback' => 'Inspection feedback',
            'bond_and_thanks' => 'Bond refunded and thank you message',
        ],
    ];

    private const MOVE_OUT_STAGES = [
        'check_in' => 'move_information',
        'decision' => 'one_week_reminder',
        'reminded' => 'room_inspection',
        'inspected' => 'inspection_feedback',
        'feedback' => 'bond_and_thanks',
        'statement' => 'bond_and_thanks',
        'refunded' => 'bond_and_thanks',
    ];

    public function scopeActivePathway(Builder $query, string $pathway): Builder
    {
        $statuses = $pathway === 'renewal' ? Tenant::ACTIVE_STATUSES : [...Tenant::ACTIVE_STATUSES, 'vacated'];

        return $query->where('decision', $pathway)->whereNull('closed_at')
            ->whereHas('tenant', fn (Builder $tenant) => $tenant->whereNull('deleted_at')
                ->whereIn('current_status', $statuses)
                ->whereColumn('accommodation_tenants.property_id', 'accommodation_move_outs.property_id'));
    }

    public function scopeWithRenewalAgreementState(Builder $query): Builder
    {
        return $query->withExists(['events as pipeline_agreement_sent' => self::renewalAgreementEvent(...)]);
    }

    private static function renewalAgreementEvent(Builder $query): Builder
    {
        return $query->where('action', 'send_renewal_agreement')
            ->whereColumn('details->renewal_form_id', 'accommodation_move_outs.renewal_form_id');
    }

    public function scopeAtPathwayStage(Builder $query, string $pathway, string $stage): Builder
    {
        return $query->where(function (Builder $matches) use ($pathway, $stage) {
            $matches->where('pathway_stage', $stage)->orWhere(function (Builder $legacy) use ($pathway, $stage) {
                $legacy->whereNull('pathway_stage');
                if ($pathway === 'move_out') {
                    $legacy->whereIn('stage', array_keys(self::MOVE_OUT_STAGES, $stage, true));

                    return;
                }
                if ($stage === 'pre_tenancy_form') {
                    $legacy->whereNull('renewal_form_id')->whereNull('closed_at');

                    return;
                }
                if ($stage === 'agreement') {
                    $legacy->whereNull('closed_at')->whereNotNull('renewal_form_id')
                        ->whereDoesntHave('events', self::renewalAgreementEvent(...));

                    return;
                }
                $legacy->where(fn (Builder $signed) => $signed->whereNotNull('closed_at')
                    ->orWhereHas('events', self::renewalAgreementEvent(...)));
            });
        });
    }

    public function pipelineStage(): ?string
    {
        if ($this->pathway_stage) {
            return $this->pathway_stage;
        }

        return match ($this->decision) {
            'renewal' => $this->closed_at || ($this->pipeline_agreement_sent ?? $this->renewalAgreementSent())
                ? 'signed_agreement' : ($this->renewal_form_id ? 'agreement' : 'pre_tenancy_form'),
            'move_out' => self::MOVE_OUT_STAGES[$this->stage] ?? null,
            default => null,
        };
    }

    public function advanceTrackedStage(string $stage): void
    {
        if (! $this->pathway_stage) {
            return;
        }

        $stages = array_keys(self::PATHWAYS[$this->decision] ?? []);
        $position = array_search($stage, $stages, true);
        if ($position !== false && $position > array_search($this->pathway_stage, $stages, true)) {
            $this->pathway_stage = $stage;
        }
    }

    protected $table = 'accommodation_move_outs';

    protected $hidden = ['renewal_token_hash'];

    protected $fillable = [
        'tenant_id', 'tenant_label', 'property_id', 'property_label', 'agreement_id', 'assignee_id', 'agreement_ends_on',
        'move_out_on', 'check_in_on', 'reminder_on', 'automatic_email', 'stage', 'decision', 'closed_at',
        'pathway_sequence', 'pathway_stage',
    ];

    protected $casts = [
        'agreement_ends_on' => 'immutable_date',
        'move_out_on' => 'immutable_date',
        'check_in_on' => 'immutable_date',
        'reminder_on' => 'immutable_date',
        'automatic_email' => 'boolean',
        'closed_at' => 'datetime',
        'renewal_token_expires_at' => 'datetime',
    ];

    public function scopePendingRenewals(Builder $query): Builder
    {
        return $query->where('decision', 'renewal')->whereNull('closed_at')->whereNotNull('renewal_form_id')
            ->whereHas('tenant', fn (Builder $tenant) => $tenant->whereNull('deleted_at')
                ->whereIn('current_status', Tenant::ACTIVE_STATUSES)
                ->whereColumn('accommodation_tenants.property_id', 'accommodation_move_outs.property_id'));
    }

    public function renewalAgreementSent(): bool
    {
        return $this->renewal_form_id && $this->events()
            ->where('action', 'send_renewal_agreement')
            ->where('details->renewal_form_id', (int) $this->renewal_form_id)
            ->exists();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class)->withTrashed();
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AccommodationMoveOutEvent::class, 'move_out_id');
    }
}
