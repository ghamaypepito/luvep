<?php

namespace App\Services\Immigration;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\User;
use App\Models\VisaApplication;
use App\Models\VisaType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Links a client's visa cases in one application history. Each application
 * has its own case, stage, and documents.
 */
class VisaApplicationService
{
    /** Personal fields carried from one visa application to the next. */
    private const COPY_FIELDS = [
        'first_name', 'middle_name', 'last_name', 'suffix', 'email', 'phone', 'dob', 'gender',
        'marital_status', 'citizenship', 'nationality', 'country_of_birth',
        'place_of_birth', 'passport_number', 'passport_expiry',
        'agent_id', 'assigned_to', 'immigration_assignee',
    ];

    /** Get (or lazily create) the registry row for a case — defaults to Visa 1. */
    public function ensureFor(Lead $lead): VisaApplication
    {
        return VisaApplication::firstOrCreate(
            ['lead_id' => $lead->id],
            [
                'root_lead_id' => $lead->id,
                'previous_lead_id' => null,
                'sequence' => 1,
                'visa_type' => $lead->inz_visa_type,
                'status' => VisaApplication::STATUS_ACTIVE,
                'opened_at' => $lead->immigration_converted_at ?? $lead->created_at ?? Carbon::now(),
            ],
        );
    }

    /** All applications in a client's chain, oldest first (for the switcher). */
    public function chainFor(Lead $lead)
    {
        $root = $this->ensureFor($lead)->root_lead_id;

        return VisaApplication::where('root_lead_id', $root)
            ->orderBy('sequence')
            ->get();
    }

    /** UI-ready chain + this case's position/lock state for the Case Profile. */
    public function chainData(Lead $lead): array
    {
        $current = $this->ensureFor($lead);

        $chain = VisaApplication::where('root_lead_id', $current->root_lead_id)
            ->orderBy('sequence')
            ->with('lead:id,inz_visa_type,immigration_stage')
            ->get()
            ->map(fn (VisaApplication $v) => [
                'lead_id' => $v->lead_id,
                'sequence' => $v->sequence,
                'visa_type' => $v->visa_type ?: $v->lead?->inz_visa_type,
                'status' => $v->status,
                'outcome' => $v->outcome ?: $v->lead?->immigration_stage,
                'is_current' => $v->lead_id === $lead->id,
            ])->values()->all();

        return [
            'sequence' => $current->sequence,
            'latest_sequence' => (int) collect($chain)->max('sequence'),
            'total' => count($chain),
            'closed' => $current->isClosed(),
            'can_start_next' => $this->canStartNext($lead, $current),
            'chain' => $chain,
        ];
    }

    private function canStartNext(Lead $lead, VisaApplication $current): bool
    {
        return $lead->is_immigration_case && ! $current->isClosed();
    }

    /**
     * Append an application to the client's history using the selected case
     * as the source for personal details and matching checklist documents.
     */
    public function startNextVisa(Lead $from, string $newVisaLabel, ?int $newVisaTypeId, ?User $by, ?int $expectedLatestSequence = null): Lead
    {
        return DB::transaction(function () use ($from, $newVisaLabel, $newVisaTypeId, $by, $expectedLatestSequence) {
            $from = Lead::whereKey($from->id)->lockForUpdate()->firstOrFail();
            $current = $this->ensureFor($from);
            abort_unless($this->canStartNext($from, $current), 422, 'Choose an open visa application to start another visa.');

            // Requests from different visa cases must lock the same row before
            // assigning the next sequence. Use a surviving row if Visa 1 was removed.
            $chain = VisaApplication::where('root_lead_id', $current->root_lead_id);
            (clone $chain)->orderBy('sequence')->orderBy('id')->lockForUpdate()->firstOrFail();
            $latest = $chain->orderByDesc('sequence')->orderByDesc('id')->lockForUpdate()->firstOrFail();

            // Pre-update clients can still append from the latest application.
            if ($expectedLatestSequence === null) {
                abort_unless($current->sequence === $latest->sequence, 422, 'Open the latest visa application and try again.');
            } elseif ($expectedLatestSequence !== $latest->sequence) {
                throw ValidationException::withMessages([
                    'expected_latest_sequence' => 'The visa list has changed. Review the applications and try again.',
                ]);
            }

            // 1. New case Lead — copy the client's personal details.
            $attrs = ['lead_id' => Lead::generateLeadId()];
            foreach (self::COPY_FIELDS as $f) {
                $attrs[$f] = $from->{$f} ?? null;
            }
            $attrs = array_merge($attrs, [
                'is_immigration_case' => true,
                'immigration_stage' => 'For Assessment',
                'inz_visa_type' => $newVisaLabel,
                'immigration_converted_at' => Carbon::now(),
                'immigration_converted_by' => $by?->id,
                'stage_updated_at' => Carbon::now(),
                'stage_updated_by' => $by?->id,
                'source' => 'second-visa',
                'status' => 'New Leads',
            ]);
            $new = Lead::create($attrs);

            // 2. Carry over the documents the new visa's checklist also asks for.
            $this->copyMatchingDocuments($from, $new, $newVisaLabel, $newVisaTypeId);

            // 3. Append to the history, even when staff start from an earlier case.
            VisaApplication::create([
                'lead_id' => $new->id,
                'root_lead_id' => $current->root_lead_id,
                'previous_lead_id' => $latest->lead_id,
                'sequence' => $latest->sequence + 1,
                'visa_type' => $newVisaLabel,
                'status' => VisaApplication::STATUS_ACTIVE,
                'opened_at' => Carbon::now(),
            ]);

            if (in_array($from->immigration_stage, ['Approved Visa', 'Decline Visa'], true)) {
                $current->update([
                    'status' => VisaApplication::STATUS_CLOSED,
                    'outcome' => $from->immigration_stage,
                    'closed_at' => now(),
                    'closed_by' => $by?->id,
                ]);
            }

            return $new;
        });
    }

    /** Copy the previous case's uploads whose checklist key the new visa shares. */
    private function copyMatchingDocuments(Lead $from, Lead $to, string $newVisaLabel, ?int $newVisaTypeId): void
    {
        $vt = $newVisaTypeId
            ? VisaType::find($newVisaTypeId)
            : VisaType::where('name', $newVisaLabel)->first();

        $newKeys = ($vt && is_array($vt->checklist_items))
            ? collect($vt->checklist_items)->pluck('key')->filter()->all()
            : [];

        if (! $newKeys) {
            return;
        }

        $docs = LeadDocument::where('lead_id', $from->id)
            ->where('source', LeadDocument::SOURCE_UPLOAD)
            ->whereIn('checklist_key', $newKeys)
            ->get();

        foreach ($docs as $d) {
            if (! $d->file_path || ! Storage::disk('local')->exists($d->file_path)) {
                continue;
            }
            $ext = pathinfo((string) $d->file_path, PATHINFO_EXTENSION);
            $newPath = "lead-documents/{$to->id}/".Str::random(40).($ext ? ".{$ext}" : '');
            Storage::disk('local')->copy($d->file_path, $newPath);

            LeadDocument::create([
                'lead_id' => $to->id,
                'checklist_key' => $d->checklist_key,
                'original_name' => $d->original_name,
                'file_path' => $newPath,
                'mime' => $d->mime,
                'size' => $d->size,
                'status' => LeadDocument::STATUS_SUBMITTED,
                'source' => LeadDocument::SOURCE_UPLOAD,
                'note' => 'Carried over from another visa application',
            ]);
        }
    }
}
