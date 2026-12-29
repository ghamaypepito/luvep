<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\Program;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class UnifiedCrmProposals
{
    public function __construct(private UnifiedCrmAgreementServices $links) {}

    public function revision(Lead $lead): string
    {
        return hash('sha256', json_encode([$lead->getKey(), $lead->proposal_review, $lead->consultancy_review,
            $lead->proposed_program_ids, $lead->proposed_program_meta, $lead->proposed_program_reasons,
            $lead->preferred_program_id, $lead->proposals()->max('id'), $lead->updated_at,
            Program::whereIn('id', $lead->proposed_program_ids ?? [])->orderBy('id')->pluck('updated_at', 'id')], JSON_THROW_ON_ERROR));
    }

    public function templates(?Lead $lead = null): array
    {
        $groups = [
            'Philippines' => ['consultancy_std_100', 'consultancy_std_150', 'consultancy_english_100'],
            'Onshore' => ['consultancy_onshore'],
            'Offshore' => ['consultancy_offshore', 'consultancy_offshore_zero'],
            'English' => ['english_engagement', 'english_offshore', 'english_offshore_1000'],
        ];
        $templates = [];
        foreach ($groups as $category => $types) {
            foreach ($types as $type) {
                $templates[$type] = [
                    'category' => $category,
                    'services' => $lead ? $this->links->defaults($lead, $type) : [],
                    'label' => ConsultancyReviewService::scenarioLabel($type),
                    'currency' => $category === 'Philippines' || $type === 'english_engagement' ? 'php' : 'nzd',
                    'modes' => $type === 'consultancy_std_150' ? ['single', 'couple'] : ['single'],
                    'items' => ConsultancyReviewService::feeItems($type),
                ];
            }
        }

        return $templates;
    }

    public function submitAgreement(Lead $lead, array $input, int $staffId): void
    {
        $templates = $this->templates();
        $type = validator($input, ['template' => ['required', 'string', \Illuminate\Validation\Rule::in(array_keys($templates))]])
            ->validate()['template'];
        $template = $templates[$type];
        $rules = ['mode' => ['required', \Illuminate\Validation\Rule::in($template['modes'])]];
        foreach ($template['items'] as $item) {
            $rules['fees.'.$item['key']] = $item['amount'] === 0 ? 'required|integer|in:0' : 'required|integer|min:1|max:99999999';
        }
        $data = validator($input, $rules)->validate();
        $overrides = ['applicant_mode' => $data['mode'], 'currency' => $template['currency']];
        foreach ($template['items'] as $item) {
            $key = match ($item['key']) {
                'school_enrolment', 'package' => 'school_enrolment_fee',
                'english_proficiency' => 'english_proficiency_fee',
                'english_review', 'english_package' => 'english_fee',
                'pte_exam' => 'pte_fee',
            };
            $overrides[$key] = (int) $data['fees'][$item['key']];
        }
        $services = $this->links->validate($lead, $input + ['services' => $this->links->defaults($lead, $type)]);
        ConsultancyReviewService::submit($lead, $type, $overrides, $staffId);
        $this->links->save($lead, 'review', $services);
    }

    public function canReview(\App\Models\User $user, string $kind): bool
    {
        return $user->canSeeModule($kind === 'proposal' ? 'program_verification.proposal' : 'program_verification.consultancy');
    }

    private function reviewData(array $review, string $kind, bool $permitted): array
    {
        if (! $permitted || ! in_array($review['status'] ?? null, ['pending', 'verified'], true)) {
            return [];
        }

        return [
            'reviewKind' => $kind,
            'changeRequest' => $review['changes_requested']['message'] ?? null,
            'verifiedAt' => $review['verified_at'] ?? null,
            'fees' => collect($review['items'] ?? [])->map(fn ($item, $key) => [
                'label' => $item['label'] ?? $key,
                'amount' => $item['amount'] ?? null,
                'currency' => $key === 'pte_exam' ? 'USD' : strtoupper($review['currency'] ?? 'php'),
                'status' => $item['status'] ?? 'needs_check',
            ])->values(),
        ];
    }

    public function proposals(Lead $lead, bool $canReview = false): array
    {
        $versions = $lead->proposals()->with('creator:id,name')->get();
        $active = array_map('intval', $lead->proposed_program_ids ?? []);
        $ids = $versions->flatMap(fn ($version) => $version->program_ids ?? [])->merge($active);
        $catalog = Program::with('school:id,name')->whereIn('id', $ids->unique())->get(['id', 'title', 'institution', 'level', 'school_id', 'intake_months', 'tuition_fee', 'tuition_fees', 'price_text'])->keyBy('id');
        $rows = [];
        if ($active) {
            // The latest snapshot normally mirrors the active shortlist. Keep older, differing snapshots.
            $latest = $versions->first();
            $mirror = $latest && array_map('intval', $latest->program_ids ?? []) === $active ? $versions->shift() : null;
            $review = $lead->proposal_review ?? [];
            $rows[] = [
                'title' => 'Study proposal',
                ...$this->reviewData($review, 'proposal', $canReview),
                ...$this->previewLink($lead, 'current'),
                'status' => $lead->proposalStatus() ?? 'live',
                'createdAt' => $mirror?->created_at ?? ($review['submitted_at'] ?? null),
                'creator' => $mirror?->creator?->name,
                'approvedAt' => $review['approved_at'] ?? null,
                'chosenAt' => $lead->preferred_program_chosen_at,
                'programs' => $this->programs($catalog, $active, $lead->preferred_program_id, $lead->proposed_program_reasons ?? [], $lead->proposed_program_meta ?? []),
            ];
        }
        foreach ($versions as $version) {
            $rows[] = [
                'title' => 'Previous study proposal',
                ...$this->previewLink($lead, 'proposal-'.$version->id),
                'status' => 'archived',
                'createdAt' => $version->created_at,
                'creator' => $version->creator?->name,
                'programs' => $this->programs($catalog, $version->program_ids ?? [], $version->selected_program_id, $version->reasons ?? []),
            ];
        }

        // Generated PDFs belong to the lead, with no foreign key to a specific shortlist.
        foreach ($lead->documents()->where('source', LeadDocument::SOURCE_GENERATED)
            ->where('checklist_key', 'agree.proposal')->with('uploader:id,name')->latest('id')->get() as $doc) {
            $rows[] = [
                'title' => 'Generated study proposal', 'status' => 'generated',
                'documentId' => $doc->id, 'filename' => $doc->original_name,
                'createdAt' => $doc->created_at, 'creator' => $doc->uploader?->name,
            ];
        }

        return array_map(fn ($row) => $row + ['services' => ['Education']], $rows);
    }

    private function programs($catalog, array $ids, ?int $selected, array $reasons, array $metadata = []): array
    {
        $programs = [];
        foreach ($ids as $id) {
            $program = $catalog->get($id);
            $meta = $metadata[$id] ?? [];
            $programs[] = [
                'title' => $program?->title ?? 'Program #'.$id,
                'school' => $meta['school'] ?? ($program?->school?->name ?: $program?->institution),
                'intake' => $meta['intake'] ?? $program?->intake_months,
                'fee' => filled($meta['fee'] ?? null) ? $meta['fee'] : $program?->verificationFee(),
                'level' => $program?->level,
                'chosen' => (int) $id === $selected,
                'reason' => $reasons[$id] ?? null,
            ] + Arr::only($meta, ['status', 'fee_confirmed']);
        }

        return $programs;
    }

    public function agreements(Lead $lead, bool $canReview = false): array
    {
        $rows = [];
        $review = $lead->consultancy_review ?? [];
        $scenario = $review['scenario'] ?? '';
        $reviewDetails = [
            'variant' => $review['scenario_label'] ?? ConsultancyReviewService::scenarioLabel($scenario),
            'mode' => $review['applicant_mode'] ?? null,
            'total' => ! empty($review['items']) ? ConsultancyReviewService::totalAmount($review) : null,
            'currency' => strtoupper($review['currency'] ?? 'php'),
            'approvedAt' => $review['approved_at'] ?? null,
        ];
        $documents = $lead->documents()
            ->where(fn ($query) => $query->whereIn('checklist_key', ['agree.consultancy', 'agree.engagement_english'])
                ->orWhere('source_variant', 'engagement:written_agreement'))
            ->with('uploader:id,name')->latest('id')->get()
            ->filter(fn ($doc) => $doc->isEducationAgreement() || $doc->isClientSharedWrittenAgreement());
        $hidden = $documents->isEmpty() ? [] : app(Immigration\CaseChecklistService::class)->hiddenKeysFor($lead);
        $disk = Storage::disk('local');
        $latestConsultancy = $documents->firstWhere('checklist_key', 'agree.consultancy');
        $matched = false;
        foreach ($documents as $doc) {
            $english = $doc->checklist_key === 'agree.engagement_english';
            $parts = explode(':', (string) $doc->source_variant);
            $type = match ($parts[0]) {
                'consultancy' => 'consultancy_'.($parts[1] ?? ''),
                'engagement-english' => 'english_engagement',
                'engagement-english-offshore' => 'english_offshore',
                'engagement-english-offshore-1000' => 'english_offshore_1000',
                default => $parts[0],
            };
            $approved = ! $matched && $scenario && $type === $scenario && $lead->consultancyStatus() === 'approved';
            $matched = $matched || $approved;
            $status = 'generated';
            // Older manual stage changes live on the lead, not on each historical PDF.
            if ($doc->is($latestConsultancy)) {
                $status = match ($lead->status) {
                    'Consultancy Agreement Sent' => 'sent',
                    default => 'generated',
                };
            }
            if ($doc->client_signed_at || $doc->client_signature_path) {
                $status = 'signed';
            } elseif ($approved && ($review['emailed'] ?? null) === false && empty($doc->notes['engagement_sent_at'])) {
                $status = 'approved';
            } elseif ($approved || ! empty($doc->notes['engagement_sent_at'])) {
                $status = 'sent';
            }
            $available = $doc->file_path && $disk->exists($doc->file_path);
            $awaiting = $available && $status !== 'signed' && $doc->status !== LeadDocument::STATUS_REJECTED
                && ! in_array($doc->checklist_key, $hidden, true);
            $rows[] = [
                'title' => $doc->isClientSharedWrittenAgreement() ? 'Written agreement'
                    : ($english ? 'English engagement agreement' : 'Consultancy agreement'),
                'serviceKey' => 'document-'.$doc->id,
                'services' => $this->links->defaults($lead, $english ? 'english' : $type),
                'signatureStatus' => $awaiting ? 'awaiting_signature' : null,
                'hasSignedPdf' => $status === 'signed' && $available,
                ...($status === 'signed' && $available ? $this->previewLink($lead, 'signed-document-'.$doc->id, false) : []),
                'documentId' => $doc->id,
                'filename' => $doc->original_name,
                'status' => $status,
                'createdAt' => $doc->created_at,
                'creator' => $doc->uploader?->name,
                'signedAt' => $doc->client_signed_at,
                'signer' => $doc->client_signer_name,
            ] + ($approved ? $reviewDetails : [
                'variant' => $type ? ConsultancyReviewService::scenarioLabel($type) : null,
                'mode' => $parts[2] ?? null,
            ]);
        }
        if (in_array($lead->consultancyStatus(), ['pending', 'verified', 'approved'], true) && ! $matched) {
            $rows[] = [
                'title' => str_starts_with($scenario, 'english') ? 'English engagement agreement' : 'Consultancy agreement',
                'serviceKey' => 'review',
                'services' => $review['crm_services'] ?? $this->links->defaults($lead, $scenario),
                'status' => $lead->consultancyStatus(),
                ...$this->reviewData($review, 'agreement', $canReview && $scenario !== ''),
                'creator' => isset($review['submitted_by']) ? \App\Models\User::find($review['submitted_by'])?->name : null,
                ...($scenario ? $this->previewLink($lead, 'review') : []),
                'createdAt' => $review['submitted_at'] ?? null,
            ] + $reviewDetails;
        }
        foreach ($lead->agreements()->with('generatedBy:id,name')->get() as $agreement) {
            $rows[] = [
                'title' => $agreement->title,
                'serviceKey' => 'agreement-'.$agreement->id,
                'services' => preg_match('/\b(Education|English|Accommodation|Immigration)\b/i', $agreement->title, $match)
                    ? [ucfirst(strtolower($match[1]))] : ['Immigration'],
                ...$this->previewLink($lead, 'agreement-'.$agreement->id,
                    ! ($agreement->signed_pdf_path ?: $agreement->pdf_path)),
                'status' => $agreement->status,
                'signatureStatus' => in_array($agreement->status, ['sent', 'viewed'], true) && ! $agreement->signed_at
                    ? 'awaiting_signature' : null,
                'hasSignedPdf' => $agreement->status === 'signed' && $agreement->signed_pdf_path && $disk->exists($agreement->signed_pdf_path),
                'creator' => $agreement->generatedBy?->name,
                'createdAt' => $agreement->created_at,
                'sentAt' => $agreement->sent_at,
                'viewedAt' => $agreement->viewed_at,
                'signedAt' => $agreement->signed_at,
                'signer' => $agreement->signer_name,
            ];
        }

        return collect($this->links->decorate($rows))->sortByDesc(fn ($row) => strtotime((string) $row['createdAt']))->values()->all();
    }

    private function previewLink(Lead $lead, string $record, bool $draft = true): array
    {
        return [
            'previewUrl' => route('unified-crm.proposal-preview', compact('lead', 'record'), false),
            'draftPreview' => $draft,
        ];
    }

    public function approvedProposal(Lead $lead, array $ids, array $reasons, \DateTimeInterface $approvedAt, bool $reconstructed = false): string
    {
        $catalog = Program::with('school')->whereIn('id', $ids)->get()->keyBy('id');
        $programs = collect($ids)->map(fn ($id) => $catalog->get($id));
        abort_if(! $ids || $programs->containsStrict(null), 404);

        return Pdf::loadView('agreements.proposal-draft', compact('lead', 'programs', 'reasons', 'approvedAt', 'reconstructed'))
            ->setPaper('a4')->output();
    }

    private function approvalPreview(Lead $lead, int $id, array $headers)
    {
        $log = \App\Models\ActivityLog::where('entity_type', Lead::class)->where('entity_id', $lead->id)
            ->whereIn('action', ['lead.crm_proposal_approved', 'lead.crm_agreement_approved'])->findOrFail($id);
        $disk = Storage::disk('local');
        $path = $log->properties['approval_pdf'] ?? null;
        if ($path) {
            abort_unless(str_starts_with($path, "crm-approvals/{$lead->id}/") && $disk->exists($path), 404);

            return response()->file($disk->path($path), $headers);
        }

        // Earlier approvals stored only a name and timestamp. Never substitute a later version.
        if ($log->action === 'lead.crm_agreement_approved') {
            $docs = $lead->documents()->where('source', LeadDocument::SOURCE_GENERATED)
                ->whereIn('checklist_key', ['agree.consultancy', 'agree.engagement_english'])
                ->where('created_at', $log->created_at)->get();
            abort_unless($docs->count() === 1, 404);
            $doc = $docs->first();
            $path = $doc->client_signed_at || $doc->client_signature_path
                ? ($doc->notes['issued_agreement']['file_path'] ?? null) : $doc->file_path;
            abort_unless($path && $disk->exists($path), 404);

            return response()->file($disk->path($path), $headers);
        }

        $version = $lead->proposals()->where('created_at', '<=', $log->created_at)->firstOrFail();
        $ids = $version->program_ids ?? [];
        $titles = Program::whereIn('id', $ids)->pluck('title', 'id');
        $name = collect($ids)->map(fn ($id) => $titles[$id] ?? null)->implode(' · ');
        abort_unless($name === \Illuminate\Support\Str::beforeLast($log->properties['record_name'], ' · No email sent'), 404);

        return response($this->approvedProposal($lead, $ids, $version->reasons ?? [], $log->created_at, true), 200, $headers);
    }

    public function preview(Lead $lead, string $record)
    {
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preview.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (str_starts_with($record, 'approval-')) {
            return $this->approvalPreview($lead, (int) substr($record, 9), $headers);
        }
        if (str_starts_with($record, 'signed-document-')) {
            $doc = $lead->documents()->findOrFail(substr($record, strlen('signed-document-')));
            abort_unless(($doc->isEducationAgreement() || $doc->isClientSharedWrittenAgreement())
                && ($doc->client_signed_at || $doc->client_signature_path) && $doc->file_path, 404);
            $disk = Storage::disk('local');
            abort_unless($disk->exists($doc->file_path), 404);

            return response()->file($disk->path($doc->file_path), $headers);
        }
        if (str_starts_with($record, 'signed-agreement-')) {
            $agreement = $lead->agreements()->findOrFail(substr($record, strlen('signed-agreement-')));
            $disk = Storage::disk('local');
            abort_unless($agreement->signed_at && $agreement->signed_pdf_path && $disk->exists($agreement->signed_pdf_path), 404);

            return response()->file($disk->path($agreement->signed_pdf_path), $headers);
        }
        if (str_starts_with($record, 'agreement-')) {
            $agreement = $lead->agreements()->findOrFail(substr($record, 10));
            abort_if($agreement->status === 'signed' && ! $agreement->signed_pdf_path, 404);
            $path = $agreement->signed_pdf_path ?: $agreement->pdf_path;
            if ($path) {
                $disk = Storage::disk('local');
                abort_unless($disk->exists($path), 404);

                return response()->file($disk->path($path), $headers);
            }
            abort_if(blank($agreement->content_rendered), 404);
            $view = 'agreements.pdf-shell';
            $payload = ['title' => $agreement->title, 'content' => $agreement->content_rendered];
        } elseif ($record === 'review') {
            $review = $lead->consultancy_review;
            abort_unless(! empty($review['scenario']) && in_array($lead->consultancyStatus(), ['pending', 'verified', 'approved'], true), 404);
            [$view, $payload] = ConsultancyReviewService::previewPayload(
                app(AgreementGenerator::class), $lead, $review['scenario'], ConsultancyReviewService::overridesForGeneration($review)
            );
            $payload['preview'] = false;
        } else {
            $version = $record === 'current' ? null : $lead->proposals()->findOrFail(substr($record, 9));
            $ids = $version ? $version->program_ids : $lead->proposed_program_ids;
            $reasons = ($version ? $version->reasons : $lead->proposed_program_reasons) ?? [];
            abort_if(empty($ids), 404);
            $catalog = Program::with('school')->whereIn('id', $ids)->get()->keyBy('id');
            $programs = collect($ids)->map(fn ($id) => $catalog->get($id));
            abort_if($programs->containsStrict(null), 404);
            $view = 'agreements.proposal-draft';
            $payload = compact('lead', 'programs', 'reasons');
        }

        $pdf = Pdf::loadView($view, $payload)->setPaper('a4');
        $pdf->render();
        $dom = $pdf->getDomPDF();
        $dom->getCanvas()->page_text(245, 12, 'DRAFT - FOR REVIEW', $dom->getFontMetrics()->getFont('Helvetica', 'bold'), 8);

        return response($pdf->output(), 200, $headers);
    }
}
