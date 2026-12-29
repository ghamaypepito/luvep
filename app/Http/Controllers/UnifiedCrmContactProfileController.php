<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadEducationExp;
use App\Models\LeadDocument;
use App\Models\LeadStudyPlan;
use App\Services\UnifiedCrmLeadActivity;
use App\Services\UnifiedCrmChecklist;
use App\Services\UnifiedCrmProposals;
use App\Services\UnifiedCrmAgreementServices;
use App\Services\VerificationApproval;
use App\Services\PaymentProofService;
use App\Support\CaseRecordAccess;
use App\Support\DocumentFiles;
use App\Support\UploadValidation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UnifiedCrmContactProfileController extends Controller
{
    private const PERSONAL_RULES = [
        'first_name' => 'required|string|max:120',
        'middle_name' => 'nullable|string|max:120',
        'last_name' => 'nullable|string|max:120',
        'suffix' => 'nullable|string|max:20',
        'preferred_name' => 'nullable|string|max:100',
        'other_names' => 'nullable|string|max:200',
        'dob' => 'nullable|date_format:Y-m-d|before:today',
        'gender' => 'nullable|string|max:30',
        'marital_status' => 'nullable|in:Single,Married,De Facto,Civil Union,Divorced,Widowed,Separated',
        'citizenship' => 'nullable|string|max:120',
        'country_of_birth' => 'nullable|string|max:120',
        'place_of_birth' => 'nullable|string|max:120',
        'residence_address_line_1' => 'nullable|string|max:200',
        'residence_address_line_2' => 'nullable|string|max:200',
        'residence_city' => 'nullable|string|max:160',
        'residence_state' => 'nullable|string|max:120',
        'residence_address_postcode' => 'nullable|string|max:20',
        'residence_country' => 'nullable|string|max:120',
    ];

    private const ASSESSMENT_RULES = [
        'has_passport' => 'nullable|boolean',
        'passport_number' => 'nullable|string|max:50',
        'passport_issuing_country' => 'nullable|string|max:120',
        'passport_issue_date' => 'nullable|date_format:Y-m-d',
        'passport_expiry' => 'nullable|date_format:Y-m-d',
        'has_children' => 'nullable|boolean',
        'number_of_children' => 'nullable|integer|min:0|max:20',
        'dependent_children_notes' => 'nullable|string|max:5000',
        'has_dependent_partner' => 'nullable|boolean',
        'partner_in_nz' => 'nullable|boolean',
        'intends_to_bring_family' => 'nullable|boolean',
        'has_health_disclosure' => 'boolean',
        'health_disclosure_notes' => 'nullable|string|max:2000',
        'has_character_disclosure' => 'boolean',
        'character_disclosure_notes' => 'nullable|string|max:2000',
        'has_been_declined_visa' => 'boolean',
        'declined_visa_details' => 'nullable|string|max:2000',
        'has_criminal_record' => 'boolean',
        'criminal_record_details' => 'nullable|string|max:2000',
        'meets_184_day_rule_two_years' => 'nullable|boolean',
    ];

    private const EMPLOYMENT_FINANCE_RULES = [
        'employment_type' => 'nullable|in:Employed,Self-employed,Unemployed,Student,Retired',
        'current_employer_name' => 'nullable|string|max:200',
        'current_position_title' => 'nullable|string|max:200',
        'current_employer_country' => 'nullable|string|max:120',
        'current_employer_phone' => 'nullable|string|max:50',
        'current_employer_email' => 'nullable|email|max:200',
        'current_employment_start_date' => 'nullable|date_format:Y-m-d',
        'current_salary_nzd' => 'nullable|numeric|min:0|max:10000000',
        'years_of_relevant_experience' => 'nullable|integer|min:0|max:80',
        'has_anzsco_listed_role' => 'nullable|boolean',
        'anzsco_code' => 'nullable|string|max:10',
        'has_nz_professional_registration' => 'nullable|boolean',
        'nz_professional_registration_body' => 'nullable|string|max:200',
        'funding_source' => 'nullable|in:Self,Sponsor,Scholarship,Loan,Mixed',
        'estimated_total_cost_nzd' => 'nullable|numeric|min:0|max:10000000',
        'available_funds_nzd' => 'nullable|numeric|min:0|max:10000000',
        'supports_partner_or_dependents' => 'nullable|boolean',
        'has_property_in_home_country' => 'nullable|boolean',
        'annual_income_nzd' => 'nullable|numeric|min:0|max:10000000',
        'annual_income_currency' => 'nullable|string|size:3',
        'bank_funds_evidence_provided' => 'nullable|boolean',
    ];

    private const EDUCATION_RULES = [
        'summary' => [
            'preferred_qualification_level' => 'nullable|string|max:120',
            'preferred_city_of_study' => 'nullable|string|max:120',
            'target_institution' => 'nullable|string|max:200',
            'highest_qualification' => 'nullable|in:Doctorate,Master,Postgraduate Diploma,Bachelor,Diploma,Certificate,High School,None',
            'highest_qualification_field' => 'nullable|string|max:200',
            'highest_qualification_country' => 'nullable|string|max:120',
            'highest_qualification_year_completed' => 'nullable|integer|min:1900|max:2050',
            'has_nzqa_assessment' => 'nullable|boolean',
            'nzqa_assessment_level' => 'nullable|string|max:120',
        ],
        'studyPlans' => [
            'preferred_course' => 'nullable|string|max:1000',
            'qualification_level' => 'required|string|max:255',
            'preferred_city' => 'nullable|string|max:255',
            'preferred_intake' => 'nullable|string|max:120',
            'english_test_taken' => 'boolean',
            'english_test_type' => 'nullable|string|max:255',
            'english_test_date' => 'nullable|date_format:Y-m-d',
            'score_overall' => 'nullable|string|max:255',
            'score_reading' => 'nullable|string|max:255',
            'score_listening' => 'nullable|string|max:255',
            'score_writing' => 'nullable|string|max:255',
            'score_speaking' => 'nullable|string|max:255',
        ],
        'educationHistory' => [
            'level' => 'required|string|max:255',
            'institution' => 'nullable|string|max:255',
            'field_of_study' => 'nullable|string|max:255',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'average_marks' => 'nullable|string|max:255',
            'gap_explanation' => 'nullable|string|max:5000',
        ],
    ];

    private const CRM_FILE_STATUSES = [
        LeadDocument::STATUS_SUBMITTED => 'Submitted',
        LeadDocument::STATUS_UNDER_REVIEW => 'Under review',
        LeadDocument::STATUS_CHECKED => 'Checked',
        LeadDocument::STATUS_APPROVED => 'Approved',
        LeadDocument::STATUS_REJECTED => 'Rejected',
    ];

    private function guard(Request $request): void
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled(), 404);
        abort_unless(CaseRecordAccess::canManage($request), 403);
    }

    private function programNotes(Lead $lead, array $meta): array
    {
        $notes = [];
        if (trim($meta['note'] ?? '') !== '') {
            $notes[] = [
                'id' => 'verification', 'body' => $meta['note'], 'author' => 'Verification note',
                'editable' => in_array($lead->proposalStatus(), ['pending', 'verified'], true),
            ];
        }
        foreach ($meta['notes'] ?? [] as $note) {
            $notes[] = [
                'id' => $note['id'] ?? null, 'body' => $note['body'] ?? '',
                'author' => $note['author'] ?? 'Staff', 'editable' => ! empty($note['id']),
                'tag' => $note['tag'] ?? 'note',
                'replies' => collect($note['replies'] ?? [])->pluck('body')->all(),
            ];
        }
        $text = collect($notes)->flatMap(fn ($note) => [$note['body'], ...($note['replies'] ?? [])])
            ->filter(fn ($text) => is_string($text) && trim($text) !== '')->implode(' · ');

        return ['programNotes' => $text, 'notes' => $notes];
    }

    public function saveProgramNote(Request $request, Lead $lead, int $program): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'id' => 'sometimes|required|string|max:64',
            'original' => 'required_with:id|string',
            'body' => 'required|string|max:'.($request->input('id') === 'verification' ? 1000 : 2000),
        ]);
        return DB::transaction(function () use ($request, $lead, $program, $data) {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_unless(in_array($program, array_map('intval', $lead->proposed_program_ids ?? []), true),
                404, 'This program is no longer on the proposal.');
            $meta = $lead->proposed_program_meta ?? [];
            $entry = $meta[$program] ?? [];
            $body = trim($data['body']);
            $original = null;
            $noteId = $data['id'] ?? null;
            if ($noteId === null) {
                $note = ProposalNoteController::makeNote($request, $data);
                $entry['notes'][] = $note;
                $noteId = $note['id'];
            } else {
                if ($data['id'] === 'verification') {
                    abort_unless(in_array($lead->proposalStatus(), ['pending', 'verified'], true), 403,
                        'Verification notes are locked after review.');
                    $original = $entry['note'] ?? null;
                } else {
                    $index = collect($entry['notes'] ?? [])->search(fn ($note) => ($note['id'] ?? null) === $data['id']);
                    abort_if($index === false, 404, 'This note no longer exists.');
                    $original = $entry['notes'][$index]['body'] ?? null;
                }
                abort_if(trim($original ?? '') !== $data['original'], 409, 'This note changed. Refresh before editing it again.');
                if (trim($original) === $body) {
                    return response()->json($this->programNotes($lead, $entry))->header('Cache-Control', 'private, no-store');
                }
                if ($noteId === 'verification') {
                    $entry['note'] = $body;
                } else {
                    $entry['notes'][$index]['body'] = $body;
                    $entry['notes'][$index]['edited_by'] = $request->user()->id;
                    $entry['notes'][$index]['edited_at'] = now()->toIso8601String();
                }
            }
            $meta[$program] = $entry;
            $lead->proposed_program_meta = $meta;
            $lead->save();
            $event = app(UnifiedCrmLeadActivity::class)->programNoteSaved($lead, $program, $noteId, $original, $body);

            return response()->json($this->programNotes($lead, $entry) + ['activity' => $event])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    public function summaries(Request $request, UnifiedCrmChecklist $checklist, UnifiedCrmProposals $records,
        \App\Services\UnifiedCrmPayments $payments): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate([
            'ids' => 'required|array|list|max:40', 'ids.*' => 'integer|distinct',
            'groups' => 'required|array|list|max:4', 'groups.*' => 'distinct|in:documents,contracts,payments,programs',
        ]);
        $rows = [];
        $leads = Lead::whereIn('id', $input['ids'])->get();
        $programs = null;
        if (in_array('programs', $input['groups'], true)) {
            $ids = $leads->flatMap(fn ($lead) => $lead->proposed_program_ids ?? [])->unique();
            $programs = \App\Models\Program::whereIn('id', $ids)->get(['id', 'title', 'level'])->keyBy('id');
        }
        foreach ($leads as $lead) {
            $row = [];
            if ($programs !== null) {
                $row['programs'] = [];
                foreach ($lead->proposed_program_ids ?? [] as $id) {
                    $program = $programs->get((int) $id);
                    if (! $program) {
                        continue;
                    }
                    $meta = $lead->proposed_program_meta[$program->id] ?? [];
                    $row['programs'][] = [
                        'id' => $program->id,
                        'proposedPrograms' => $program->title,
                        'qualificationLevels' => $program->level ? 'Level '.$program->level : '',
                        'verificationStatus' => match ($meta['status'] ?? null) {
                            'verified' => 'Verified',
                            'needs_check' => 'Needs check',
                            default => 'Not reviewed',
                        },
                        ...$this->programNotes($lead, $meta),
                    ];
                }
            }
            if (in_array('documents', $input['groups'], true)) {
                $items = collect($checklist->sections($lead))->pluck('items')->flatten(1);
                $row['documentProgress'] = $items->where('status', 'accepted')->count().' / '.$items->count();
                $row['documentAttention'] = $items->where('status', 'needs_attention')->count();
                $row['documentReview'] = $items->where('status', 'under_review')->count();
            }
            if (in_array('contracts', $input['groups'], true)) {
                $agreements = collect($records->agreements($lead));
                $latest = $agreements->first();
                $row['agreementStatus'] = $latest['signatureStatus'] ?? $latest['status'] ?? null;
                $row['signedAgreements'] = $agreements->where('status', 'signed')->count();
                $row['proposalStatus'] = $lead->proposalStatus() ?? ($lead->proposed_program_ids ? 'live' : null);
            }
            if (in_array('payments', $input['groups'], true)) {
                $billing = $payments->forLead($lead);
                $invoices = collect($billing['invoices']);
                $row['unpaidInvoices'] = $invoices->where('outstanding', '>', 0)->count();
                $row['overdueInvoices'] = $invoices->where('status', 'overdue')->count();
                $row['lastPayment'] = $billing['history'][0]['date'] ?? null;
                $row['balance'] = $invoices->contains('status', 'review') ? 'Needs review' :
                    $invoices->whereNotNull('outstanding')->groupBy('currency')
                        ->map(fn ($group, $currency) => $currency.' '.number_format($group->sum('outstanding') / 100, 2))
                        ->implode(' · ');
            }
            $rows[$lead->id] = $row;
        }
        return response()->json((object) $rows)->header('Cache-Control', 'private, no-store');
    }

    public function payments(Request $request, Lead $lead, \App\Services\UnifiedCrmPayments $payments): JsonResponse
    {
        $this->guard($request);
        return response()->json($payments->forLead($lead))->header('Cache-Control', 'private, no-store');
    }

    public function recordPayment(Request $request, Lead $lead, string $record, \App\Services\UnifiedCrmPayments $payments): JsonResponse
    {
        $this->guard($request);
        abort_unless(app(PaymentProofService::class)->canReview($request->user()), 403);
        $data = $request->validate([
            'amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'method' => ['required', Rule::in(['Bank transfer', 'Cash', 'Card', 'Other'])],
            'reference' => ['required', 'string', 'max:120', 'not_regex:/\(CFP-\d+\)/i'],
            'expected' => 'required|integer|min:1',
            'currency' => 'required|string|size:3',
            'number' => 'required|string',
        ]);
        return response()->json($payments->record($lead, $record, $data))->header('Cache-Control', 'private, no-store');
    }

    public function invoicePreview(Request $request, Lead $lead, string $record, \App\Services\UnifiedCrmPayments $payments)
    {
        $this->guard($request);
        return $payments->preview($lead, $record);
    }

    public function proposals(Request $request, Lead $lead, UnifiedCrmProposals $records): JsonResponse
    {
        $this->guard($request);

        return response()->json([
            'templates' => $records->templates($lead),
            'serviceOptions' => app(UnifiedCrmAgreementServices::class)->available($lead),
            'revision' => $records->revision($lead),
            'hasShortlist' => ! empty($lead->proposed_program_ids),
            'agreementInReview' => in_array($lead->consultancyStatus(), ['pending', 'verified'], true),
            'proposals' => $records->proposals($lead, $records->canReview($request->user(), 'proposal')),
            'agreements' => $records->agreements($lead, $records->canReview($request->user(), 'agreement')),
        ])->header('Cache-Control', 'no-store');
    }

    public function reviewSubmission(Request $request, Lead $lead, string $kind, UnifiedCrmProposals $records): JsonResponse
    {
        $this->guard($request);
        $user = $request->user();
        abort_unless($records->canReview($user, $kind), 403);
        $data = $request->validate([
            'revision' => 'required|string',
            'action' => 'required|in:verify,approve,changes',
            'message' => 'required_if:action,changes|nullable|string|max:2000',
            'confirmed' => 'accepted_if:action,approve',
            'send_email' => 'prohibited',
        ]);
        $issued = null;
        $snapshot = null;
        try {
            $event = DB::transaction(function () use ($lead, $records, $kind, $data, $user, &$issued, &$snapshot) {
                $current = Lead::lockForUpdate()->findOrFail($lead->id);
                abort_if($records->revision($current) !== $data['revision'], 409,
                    'This review changed. Refresh the list and check the latest details.');
                $proposal = $kind === 'proposal';
                $field = $proposal ? 'proposal_review' : 'consultancy_review';
                $review = $current->{$field};
                $oldStatus = $review['status'] ?? null;
                abort_unless(in_array($review['status'] ?? null, ['pending', 'verified'], true), 422, 'This review is closed.');
                if ($proposal) {
                    abort_if(isset($review['arp']), 409, 'Review this ARP proposal in admin verification.');
                    $ids = $current->proposed_program_ids ?? [];
                    abort_unless($ids && \App\Models\Program::whereIn('id', $ids)->count() === count($ids), 422, 'Check the program shortlist.');
                } else {
                    $scenario = $review['scenario'] ?? '';
                    abort_unless(isset($records->templates()[$scenario]) || $scenario === 'consultancy_voucher_150', 422, 'Unknown agreement template.');
                }

                if ($data['action'] === 'changes') {
                    $review['status'] = 'pending';
                    $review['changes_requested'] = [
                        'message' => trim($data['message']), 'by' => $user->id, 'at' => now()->toIso8601String(),
                        ($proposal ? 'program_ids' : 'item_keys') => [],
                    ];
                    unset($review['verified_by'], $review['verified_at']);
                } else {
                    if ($review['status'] === 'pending') {
                        $review['status'] = 'verified';
                        $review['verified_at'] = now()->toIso8601String();
                        $review['verified_by'] = $user->id;
                        unset($review['changes_requested']);
                    } else {
                        abort_if($data['action'] === 'verify', 422, 'Already verified.');
                    }
                }
                $current->{$field} = $review;
                if ($data['action'] !== 'approve') {
                    $current->saveOrFail();
                } elseif ($proposal) {
                    // Overall approval does not certify individual tuition amounts.
                    VerificationApproval::proposal($current, $user, false, false);
                } else {
                    VerificationApproval::agreement($current, $user, true, false, $issued);
                    $links = app(UnifiedCrmAgreementServices::class);
                    $links->save($current, 'document-'.$issued->id, $review['crm_services'] ?? $links->defaults($current, $scenario));
                }
                if ($data['action'] === 'approve') {
                    $snapshot = "crm-approvals/{$current->id}/".\Illuminate\Support\Str::uuid().'.pdf';
                    $disk = Storage::disk('local');
                    $saved = $proposal
                        ? $disk->put($snapshot, $records->approvedProposal($current, $current->proposed_program_ids, $current->proposed_program_reasons ?? [], now()))
                        : $disk->copy($issued->file_path, $snapshot);
                    if (! $saved) {
                        throw new \RuntimeException('Could not save the approval PDF.');
                    }
                }
                return app(UnifiedCrmLeadActivity::class)->submissionReviewed($current, $kind, $oldStatus, $data['action'], $snapshot);
            });
        } catch (Throwable $error) {
            if ($snapshot) {
                Storage::disk('local')->delete($snapshot);
            }
            if ($issued?->file_path) {
                Storage::disk('local')->delete($issued->file_path);
            }
            throw $error;
        }

        $response = $this->proposals($request, $lead->refresh(), $records);
        return $response->setData($response->getData(true) + ['activity' => $event]);
    }

    public function agreementServices(Request $request, Lead $lead, UnifiedCrmProposals $records, UnifiedCrmAgreementServices $links): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate(['key' => 'required|string', 'revision' => 'required|string',
            'previous' => 'required|array|list', 'services' => 'required|array|list']);
        return DB::transaction(function () use ($lead, $records, $links, $input, $request) {
            $current = Lead::lockForUpdate()->findOrFail($lead->id);
            $row = collect($records->agreements($current))->firstWhere('serviceKey', $input['key']);
            abort_unless($row, 404);
            abort_if($records->revision($current) !== $input['revision'] || $row['services'] !== $input['previous'],
                409, 'This agreement changed. Refresh and try again.');
            $services = $links->validate($current, $input, $row['services']);
            $links->save($current, $row['serviceKey'], $services);
            $activity = null;
            if (array_diff($services, $row['services']) || array_diff($row['services'], $services)) {
                $activity = app(UnifiedCrmLeadActivity::class)->agreementServicesChanged($current, $row, $services);
            }
            $response = $this->proposals($request, $current, $records);
            return $response->setData($response->getData(true) + ['activity' => $activity]);
        });
    }

    public function submitForVerification(Request $request, Lead $lead, UnifiedCrmProposals $records): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'kind' => 'required|in:proposal,agreement',
            'revision' => 'required|string',
        ]);

        return DB::transaction(function () use ($request, $lead, $records, $data) {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_if($records->revision($locked) !== $data['revision'], 409,
                'The contact’s proposals or agreements changed. Reopen the tab before submitting.');

            // Use the existing queues without triggering outbound automations in local CRM.
            if ($data['kind'] === 'proposal') {
                abort_if(isset($locked->proposal_review['arp']), 409, 'Manage this ARP proposal in admin verification.');
                $input = $request->validate([
                    'program_ids' => 'required|array|list|min:1|max:5',
                    'program_ids.*' => ['integer', 'distinct', Rule::exists('programs', 'id')->where('status', 'published')],
                    'reasons' => 'nullable|array|max:5',
                    'reasons.*' => 'nullable|string|max:1000',
                    'replace' => ! empty($locked->proposed_program_ids) ? 'accepted' : 'sometimes|boolean',
                ]);
                app(\App\Services\StudyProposalSubmission::class)->save($locked, $input, $request->user()->id, true);
            } else {
                abort_if(in_array($locked->consultancyStatus(), ['pending', 'verified'], true), 409,
                    'An agreement is already in verification for this contact.');
                $records->submitAgreement($locked, $request->all(), $request->user()->id);
            }

            return $this->proposals($request, $locked->refresh(), $records);
        });
    }

    public function proposalPreview(Request $request, Lead $lead, string $record, UnifiedCrmProposals $records)
    {
        $this->guard($request);

        return $records->preview($lead, $record);
    }

    public function contactFiles(Request $request, Lead $lead): JsonResponse
    {
        $this->guard($request);

        return $this->contactFilesResponse($lead);
    }

    private function contactFilesResponse(Lead $lead, ?array $activity = null): JsonResponse
    {
        $checklist = app(UnifiedCrmChecklist::class);
        $sections = $checklist->sections($lead);
        $extraKeys = $checklist->extraKeys($lead);
        $catalog = collect($checklist->catalog($lead))->pluck('items')->flatten(1);
        $names = $catalog->pluck('name', 'id');
        $keys = $names->keys();
        $files = $lead->documents()->where(fn ($q) => $q->whereIn('source_variant', array_keys(UnifiedCrmChecklist::CRM_FILE_SERVICES))
            ->orWhereIn('checklist_key', $keys))
            ->with('reviewer:id,name')->latest('id')->get(['id', 'original_name', 'reviewed_by', 'checklist_key', 'source_variant', 'status', 'size', 'mime', 'created_at', 'file_path'])
            ->map(fn ($file) => [
                'id' => $file->id,
                'name' => $file->original_name ?: 'Document #'.$file->id,
                'reviewer' => $file->reviewer?->name,
                'service' => UnifiedCrmChecklist::CRM_FILE_SERVICES[$file->source_variant] ?? 'Checklist',
                'manageable' => isset(UnifiedCrmChecklist::CRM_FILE_SERVICES[$file->source_variant]),
                'linkable' => isset(UnifiedCrmChecklist::CRM_FILE_SERVICES[$file->source_variant]),
                'checklistKeys' => array_values(array_unique(array_filter([$file->checklist_key, ...($extraKeys[$file->id] ?? [])]))),
                'checklistKey' => $file->checklist_key,
                'status' => self::CRM_FILE_STATUSES[$file->status] ?? $file->status,
                'statusValue' => $file->status,
                'size' => $file->size,
                'mime' => $file->mime,
                'uploadBatch' => $file->source_variant === 'crm-upload' ? basename(dirname($file->file_path)) : null,
                'addedAt' => $file->created_at?->toJSON(),
                'previewUrl' => in_array($file->mime, ['application/pdf', 'image/jpeg', 'image/png'], true)
                    ? route('admin.documents.download', ['docId' => $file->id, 'inline' => 1], false) : null,
                'downloadUrl' => route('admin.documents.download', ['docId' => $file->id], false),
            ]);

        $linkedNames = $names->only($files->pluck('checklistKeys')->flatten()->all());
        $activeKeys = collect($sections)->pluck('items')->flatten(1)->pluck('id');

        return response()->json(['files' => $files, 'sections' => array_values($sections),
            'requirementNames' => $linkedNames,
            'inactiveServices' => $catalog->pluck('services', 'id')->only($linkedNames->keys()->all())->except($activeKeys->all()),
            'inactiveReviews' => $linkedNames->except($activeKeys->all())
                ->map(fn ($name, $key) => $lead->document_checklist[$key]['status'] ?? 'submitted'),
            'linkedServices' => $checklist->linkedServices($lead),
            'itemStatuses' => UnifiedCrmChecklist::ITEMS, 'sectionStatuses' => UnifiedCrmChecklist::GROUPS,
            'limits' => $this->contactFileLimits(), 'statuses' => self::CRM_FILE_STATUSES, 'activity' => $activity])->header('Cache-Control', 'no-store');
    }

    public function reviewDocument(Request $request, Lead $lead, UnifiedCrmChecklist $checklist, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate([
            'kind' => ['required', Rule::in(['section', 'item', 'link', 'unlink'])],
            'key' => 'required|string|max:255',
            'previous' => 'present|nullable|string',
            'file' => 'required_if:kind,link,unlink|integer',
            'status' => $request->input('kind') === 'section'
                ? ['required', Rule::in(array_keys(UnifiedCrmChecklist::GROUPS))]
                : ['present_if:kind,item', 'nullable', Rule::in(array_keys(UnifiedCrmChecklist::ITEMS))],
        ]);

        return DB::transaction(function () use ($request, $lead, $input, $checklist, $activity) {
            $locked = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $event = $checklist->change($locked, $request->user(), $input, $activity);

            return $this->contactFilesResponse($locked, $event);
        });
    }

    public function manageContactFile(Request $request, Lead $lead, int $document, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate([
            'action' => 'required|in:rename,status,delete',
            'name' => ['required_if:action,rename', 'string', 'max:255', 'regex:~^[^\x00-\x1F\x7F/\\\\]+$~uD'],
            'status' => ['required_if:action,status', Rule::in(array_keys(self::CRM_FILE_STATUSES))],
        ]);

        $event = DB::transaction(function () use ($request, $lead, $document, $input, $activity) {
            $lead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $file = $lead->documents()->whereIn('source_variant', array_keys(UnifiedCrmChecklist::CRM_FILE_SERVICES))
                ->whereKey($document)->lockForUpdate()->firstOrFail();

            switch ($input['action']) {
                case 'rename':
                    $oldName = $file->original_name;
                    if ($oldName === $input['name']) {
                        return null;
                    }

                    $file->original_name = $input['name'];
                    $file->saveQuietly();

                    return $activity->fileChanged($file, 'lead.crm_file_renamed', [
                        ['label' => 'File name', 'old' => $oldName, 'new' => $file->original_name],
                    ]);

                case 'status':
                    $oldStatus = $file->status;
                    if ($oldStatus === $input['status']) {
                        return null;
                    }

                    $file->fill([
                        'status' => $input['status'],
                        'reviewed_by' => $request->user()->id,
                        'reviewed_at' => now(),
                    ])->saveQuietly();

                    return $activity->fileChanged($file, 'lead.crm_file_status_changed', [
                        ['label' => 'Status', 'old' => self::CRM_FILE_STATUSES[$oldStatus] ?? $oldStatus,
                            'new' => self::CRM_FILE_STATUSES[$file->status]],
                    ]);

                case 'delete':
                    PaymentProofService::assertEvidenceCanBeDeleted($file);
                    $checklist = app(UnifiedCrmChecklist::class);
                    $keys = [$file->checklist_key, ...($checklist->extraKeys($lead)[$file->id] ?? [])];
                    $path = $file->file_path;
                    $file->deleteQuietly();
                    DB::afterCommit(function () use ($path) {
                        try {
                            DocumentFiles::delete($path);
                        } catch (Throwable $failure) {
                            report($failure);
                        }
                    });

                    $changes = [];
                    $items = collect($checklist->catalog($lead))->pluck('items')->flatten(1)->keyBy('id');
                    foreach (array_unique(array_filter($keys)) as $key) {
                        if (isset($items[$key]) && empty($lead->document_checklist[$key]['status'])
                            && ! $checklist->hasAttachment($lead, $key)) {
                            $changes[] = ['label' => $items[$key]['name'], 'old' => 'Submitted', 'new' => 'Pending'];
                        }
                    }

                    return $activity->fileChanged($file, 'lead.crm_file_deleted', $changes);
            }
        });

        return $this->contactFilesResponse($lead, $event);
    }

    private function contactFileLimits(): array
    {
        $maxFiles = 10;
        $fileBytes = UploadValidation::DOCUMENT_MAX_KB * 1024;
        $phpFileBytes = ini_parse_quantity(ini_get('upload_max_filesize'));
        $phpPostBytes = ini_parse_quantity(ini_get('post_max_size'));
        if ($phpFileBytes > 0) {
            $fileBytes = min($fileBytes, $phpFileBytes);
        }

        return [
            'count' => $maxFiles,
            'fileBytes' => $fileBytes,
            'batchBytes' => $phpPostBytes > 0 ? min($maxFiles * $fileBytes, max(0, $phpPostBytes - 65536)) : $maxFiles * $fileBytes,
        ];
    }

    public function uploadContactFiles(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $limits = $this->contactFileLimits();
        $input = $request->validate([
            'batch' => 'required|uuid',
            'files' => 'required|array|min:1|max:'.$limits['count'],
            'files.*' => 'required|'.UploadValidation::document(),
        ], ['files.*.uploaded' => 'A file could not be uploaded. Check the per-file size limit and try again.']);
        $files = array_values($input['files']);
        if (array_sum(array_map(fn ($file) => $file->getSize(), $files)) > $limits['batchBytes']) {
            throw ValidationException::withMessages(['files' => 'These files exceed the total upload limit. Remove a file and try again.']);
        }

        $written = [];
        try {
            $event = DB::transaction(function () use ($request, $lead, $input, $files, $activity, &$written) {
                $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
                $batch = strtolower($input['batch']);
                $folder = "lead-documents/{$lead->id}/crm/".$batch;
                if ($lead->documents()->where('source_variant', 'crm-upload')->where('file_path', 'like', $folder.'/%')->exists()) {
                    return $activity->fileUploadEvent($lead, $batch);
                }

                foreach ($files as $index => $file) {
                    $filename = ($index + 1).'.'.$file->extension();
                    $written[] = $folder.'/'.$filename;
                    if ($file->storeAs($folder, $filename, 'local') === false) {
                        throw new RuntimeException('Could not store contact file.');
                    }
                    $lead->documents()->make([
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'file_path' => $folder.'/'.$filename, 'mime' => $file->getMimeType(), 'size' => $file->getSize(),
                        'status' => LeadDocument::STATUS_SUBMITTED, 'source' => LeadDocument::SOURCE_UPLOAD,
                        'source_variant' => 'crm-upload', 'uploaded_by' => $request->user()->id,
                    ])->saveQuietly();
                }

                return $activity->filesUploaded($lead, $batch, count($files));
            });
        } catch (Throwable $failure) {
            if ($written) {
                Storage::disk('local')->delete($written);
            }
            throw $failure;
        }

        return $this->contactFilesResponse($lead, $event);
    }

    public function personal(Request $request, Lead $lead): JsonResponse
    {
        $this->guard($request);
        return $this->personalResponse($lead);
    }

    public function updatePersonal(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate($this->patchRules(self::PERSONAL_RULES, 'version'));
        $changes = $input['fields'];
        if (array_key_exists('last_name', $changes) && $changes['last_name'] === null) {
            $changes['last_name'] = '';
        }

        return DB::transaction(function () use ($request, $lead, $input, $changes, $activity) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $before = $this->version($lead);
            abort_unless(hash_equals($before, $input['version']), 409, 'This contact changed while you were editing. Reload personal information to continue.');
            if (CaseRecordAccess::nameLocked($request, $lead)) {
                CaseRecordAccess::authorizeNameChanges($request, $lead, $changes, CaseRecordAccess::NAME_FIELDS);
            }

            $lead->fill($changes);
            $event = null;
            if ($lead->isDirty()) {
                $lead->saveQuietly();
                $event = $activity->personalInformationUpdated($lead);
            }

            return $this->personalResponse($lead->refresh(), ['previousVersion' => $before, 'activity' => $event]);
        });
    }

    private function personalResponse(Lead $lead, array $extra = []): JsonResponse
    {
        $fields = $lead->only(array_keys(self::PERSONAL_RULES));
        $fields['dob'] = $lead->dob?->toDateString();

        return response()->json([
            'fields' => $fields,
            'name' => trim(implode(' ', array_filter([$lead->first_name, $lead->middle_name, $lead->last_name]))),
            'version' => $this->version($lead),
            ...$extra,
        ])->header('Cache-Control', 'no-store');
    }

    public function assessment(Request $request, Lead $lead): JsonResponse
    {
        $this->guard($request);

        return $this->assessmentResponse($lead, $request->boolean('edit'));
    }

    public function updateAssessment(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $rules = ['version' => 'required|string|size:64', 'fields' => 'required|array|min:1'];
        foreach (self::ASSESSMENT_RULES as $field => $rule) {
            $rules['fields.'.$field] = 'sometimes|'.$rule;
        }
        $input = $request->validate($rules);
        $changes = array_intersect_key($input['fields'], self::ASSESSMENT_RULES);

        return DB::transaction(function () use ($lead, $input, $changes, $activity) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $before = $this->version($lead);
            abort_unless(hash_equals($before, $input['version']), 409, 'This contact changed while you were editing. Reload the assessment to continue.');

            $current = $this->assessmentFields($lead);
            $this->validateDependencies($changes, array_replace($current, $changes));
            foreach ($changes as $field => $value) {
                if ($value !== $current[$field]) {
                    $lead->setAttribute($field, $value);
                }
            }

            $event = null;
            if ($lead->isDirty()) {
                $lead->saveQuietly();
                $event = $activity->assessmentUpdated($lead);
            }

            return $this->assessmentResponse($lead->refresh(), false, ['previousVersion' => $before, 'activity' => $event]);
        });
    }

    public function employmentFinances(Request $request, Lead $lead): JsonResponse
    {
        $this->guard($request);

        return $this->employmentFinancesResponse($lead);
    }

    public function updateEmploymentFinances(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $input = $request->validate($this->patchRules(self::EMPLOYMENT_FINANCE_RULES, 'version'));

        return DB::transaction(function () use ($lead, $input, $activity) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $before = $this->version($lead);
            abort_unless(hash_equals($before, $input['version']), 409, 'This contact changed. Reload Employment & finances to continue.');

            $changes = $input['fields'];
            $lead->fill($changes);
            if (($lead->isDirty('employment_type') || $lead->isDirty('current_employer_name'))
                && in_array($lead->employment_type, ['Employed', 'Self-employed'], true)
                && blank($lead->current_employer_name)) {
                throw ValidationException::withMessages(['fields.current_employer_name' => 'Enter an employer name when employed or self-employed.']);
            }

            $event = null;
            if ($lead->isDirty()) {
                $lead->saveQuietly();
                $event = $activity->employmentFinancesUpdated($lead);
            }

            return $this->employmentFinancesResponse($lead->refresh(), ['previousVersion' => $before, 'activity' => $event]);
        });
    }

    private function employmentFinancesResponse(Lead $lead, array $extra = []): JsonResponse
    {
        $fields = $this->profileFields($lead, self::EMPLOYMENT_FINANCE_RULES);

        return response()->json(['fields' => $fields, 'version' => $this->version($lead), ...$extra])
            ->header('Cache-Control', 'no-store');
    }

    public function educationDetails(Request $request, Lead $lead): JsonResponse
    {
        $this->guard($request);

        return $this->educationResponse($lead, $this->educationRecords($lead));
    }

    public function updateEducationDetails(Request $request, Lead $lead, UnifiedCrmLeadActivity $activity): JsonResponse
    {
        $this->guard($request);
        $options = $request->validate([
            'section' => 'required|in:summary,studyPlans,educationHistory',
            'action' => 'sometimes|in:delete',
        ]);
        $section = $options['section'];
        $deleting = ($options['action'] ?? null) === 'delete';
        abort_if($deleting && $section === 'summary', 422, 'Select a study plan or education record to delete.');
        $input = $request->validate($deleting ? [
            'educationVersion' => 'required|string|size:64',
            'recordId' => 'required|integer|min:1',
            'fields' => 'prohibited',
        ] : [
            ...$this->patchRules(self::EDUCATION_RULES[$section], 'educationVersion'),
            'recordId' => $section === 'summary' ? 'prohibited' : 'nullable|integer|min:1',
        ]);

        return DB::transaction(function () use ($lead, $input, $section, $activity, $deleting) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $before = $this->version($lead);
            $records = $this->educationRecords($lead, lock: true);
            abort_unless(hash_equals($this->educationVersion($lead, $records), $input['educationVersion']), 409,
                'This contact or their education records changed. Reload Education pathway to continue.');

            if ($deleting) {
                $record = $records[$section]->find($input['recordId']);
                abort_unless($record, 404);
                $recordName = UnifiedCrmLeadActivity::educationRecordName($section, $record->getAttributes());
                $record->delete();

                return $this->educationResponse($lead->refresh(), $this->educationRecords($lead), [
                    'previousVersion' => $before, 'activity' => $activity->educationRecordDeleted($lead, $section, $recordName),
                ]);
            }

            $fields = $input['fields'];
            $record = $lead;
            if ($section !== 'summary') {
                $relation = $section === 'studyPlans' ? $lead->studyPlans() : $lead->educationExps();
                $record = isset($input['recordId']) ? $records[$section]->find($input['recordId']) : $relation->make();
                abort_unless($record, 404);
                $this->validateEducationRecord($record, $fields);
            }

            $rules = self::EDUCATION_RULES[$section];
            $previousFields = $record->exists && $section !== 'summary' ? $this->profileFields($record, $rules) : null;
            $record->fill($fields);
            $event = null;
            if ($record->isDirty() || ! $record->exists) {
                if ($record instanceof LeadStudyPlan) {
                    $record->save(); // Apply the existing per-program intake synchronization.
                } else {
                    $record->saveQuietly();
                }
                if ($section === 'summary') {
                    $event = $activity->educationPreferencesUpdated($lead);
                } else {
                    $record->refresh();
                    $event = $activity->educationRecordSaved($lead, $section, $record->id, UnifiedCrmLeadActivity::educationRecordName($section, $record->getAttributes()),
                        $previousFields, $this->profileFields($record, $rules));
                }
            }

            return $this->educationResponse($lead->refresh(), $this->educationRecords($lead), [
                'previousVersion' => $before, 'activity' => $event,
            ]);
        });
    }

    private function validateEducationRecord(LeadStudyPlan|LeadEducationExp $record, array $fields): void
    {
        if ($record instanceof LeadStudyPlan) {
            if ($record->exists && ($record->program_schools || $record->program_intakes)
                && array_key_exists('preferred_course', $fields) && $fields['preferred_course'] !== $record->preferred_course) {
                throw ValidationException::withMessages(['fields.preferred_course' => 'Update linked program choices in the Education portal.']);
            }
            if (! $record->exists) {
                $errors = [];
                foreach (['preferred_course' => 'Enter a preferred course.', 'qualification_level' => 'Enter a qualification level.'] as $field => $message) {
                    if (blank($fields[$field] ?? null)) {
                        $errors['fields.'.$field] = $message;
                    }
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }
            return;
        }

        if (! $record->exists && blank($fields['level'] ?? null)) {
            throw ValidationException::withMessages(['fields.level' => 'Enter a qualification level.']);
        }
        if (array_key_exists('start_date', $fields) || array_key_exists('end_date', $fields)) {
            $dates = array_replace($this->profileFields($record, ['start_date' => 'date', 'end_date' => 'date']), $fields);
            if ($dates['start_date'] && $dates['end_date'] && $dates['end_date'] < $dates['start_date']) {
                throw ValidationException::withMessages(['fields.end_date' => 'End date must be on or after the start date.']);
            }
        }
    }

    private function educationRecords(Lead $lead, bool $lock = false): array
    {
        return [
            'studyPlans' => $lead->studyPlans()->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get(),
            'educationHistory' => $lead->educationExps()->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get(),
        ];
    }

    private function educationVersion(Lead $lead, array $records): string
    {
        return hash('sha256', json_encode([
            $this->version($lead),
            ...array_map(fn ($rows) => $rows->map->getAttributes()->all(), $records),
        ], JSON_THROW_ON_ERROR));
    }

    private function educationResponse(Lead $lead, array $records, array $extra = []): JsonResponse
    {
        $payload = ['fields' => $this->profileFields($lead, self::EDUCATION_RULES['summary'])];
        foreach ($records as $section => $rows) {
            $payload[$section] = $rows->map(function ($record) use ($section) {
                $row = ['id' => $record->id, 'fields' => $this->profileFields($record, self::EDUCATION_RULES[$section])];
                if ($record instanceof LeadStudyPlan) {
                    $row['linkedPrograms'] = (bool) ($record->program_schools || $record->program_intakes);
                }

                return $row;
            });
        }

        return response()->json([
            ...$payload, 'version' => $this->version($lead),
            'educationVersion' => $this->educationVersion($lead, $records), ...$extra,
        ])->header('Cache-Control', 'no-store');
    }

    private function profileFields(Model $record, array $rules): array
    {
        $fields = $record->only(array_keys($rules));
        foreach ($fields as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $fields[$key] = $value->format('Y-m-d');
            }
        }

        return $fields;
    }

    private function patchRules(array $fields, string $version): array
    {
        $rules = [
            $version => 'required|string|size:64',
            'fields' => ['required', 'array:'.implode(',', array_keys($fields)), 'min:1'],
        ];
        foreach ($fields as $field => $rule) {
            $rules['fields.'.$field] = 'sometimes|'.$rule;
        }

        return $rules;
    }

    private function validateDependencies(array $changes, array $values): void
    {
        $pairs = [
            'has_passport' => ['passport_number', 1, 'Enter the passport number.'],
            'has_health_disclosure' => ['health_disclosure_notes', 10, 'Enter at least 10 characters about the health disclosure.'],
            'has_character_disclosure' => ['character_disclosure_notes', 10, 'Enter at least 10 characters about the character disclosure.'],
            'has_been_declined_visa' => ['declined_visa_details', 10, 'Enter at least 10 characters about the visa refusal.'],
            'has_criminal_record' => ['criminal_record_details', 10, 'Enter at least 10 characters about the criminal record.'],
        ];
        $errors = [];
        foreach ($pairs as $flag => [$field, $minimum, $message]) {
            if ($values[$flag] && (array_key_exists($flag, $changes) || array_key_exists($field, $changes))
                && mb_strlen(trim((string) $values[$field])) < $minimum) {
                $errors['fields.'.$field] = $message;
            }
        }
        if ($values['has_children'] && (array_key_exists('has_children', $changes) || array_key_exists('number_of_children', $changes))
            && (int) $values['number_of_children'] < 1) {
            $errors['fields.number_of_children'] = 'Enter at least one child when the contact has children.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assessmentFields(Lead $lead): array
    {
        $fields = $lead->only(array_keys(self::ASSESSMENT_RULES));
        // Registration has historically stored Yes/No strings in this column.
        $fields['has_passport'] = filter_var($lead->getRawOriginal('has_passport'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($lead->getRawOriginal('has_passport') === null || $lead->getRawOriginal('has_passport') === '') {
            $fields['has_passport'] = null;
        }
        $fields['passport_issue_date'] = $lead->passport_issue_date?->toDateString();
        $fields['passport_expiry'] = $lead->passport_expiry?->toDateString();

        return $fields;
    }

    private function assessmentResponse(Lead $lead, bool $editing, array $extra = []): JsonResponse
    {
        $fields = $this->assessmentFields($lead);
        $number = $fields['passport_number'];
        if (! $editing && $number !== null) {
            $fields['passport_number'] = '••••'.(mb_strlen($number) > 4 ? ' '.mb_substr($number, -4) : '');
        }

        return response()->json(['fields' => $fields, 'version' => $this->version($lead), ...$extra])
            ->header('Cache-Control', 'no-store');
    }

    private function version(Lead $lead): string
    {
        return hash('sha256', json_encode($lead->getAttributes(), JSON_THROW_ON_ERROR));
    }
}
