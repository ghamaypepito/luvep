<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\LeadEducationExp;
use App\Models\LeadStudyPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class UnifiedCrmLeadActivity
{
    private const ACTION = 'lead.crm_updated';

    private const DOCUMENT_TITLES = [
        'lead.crm_requirement_status' => 'Document status changed',
        'lead.crm_section_status' => 'Document section status changed',
    ];

    private const FILE_UPDATE_TITLES = [
        'lead.crm_document_linked' => 'Document linked',
        'lead.crm_document_unlinked' => 'Document unlinked',
        'lead.crm_file_renamed' => 'File renamed',
        'lead.crm_file_status_changed' => 'File status changed',
        'lead.crm_file_deleted' => 'File deleted',
    ];

    private const EDUCATION_DELETE_ACTIONS = [
        'studyPlans' => 'lead.crm_study_plan_deleted',
        'educationHistory' => 'lead.crm_education_record_deleted',
    ];

    private const EDUCATION_ADD_ACTIONS = [
        'studyPlans' => 'lead.crm_study_plan_added',
        'educationHistory' => 'lead.crm_education_record_added',
    ];

    private const EDUCATION_EDIT_ACTIONS = [
        'studyPlans' => 'lead.crm_study_plan_updated',
        'educationHistory' => 'lead.crm_education_record_updated',
    ];

    private const EDUCATION_FIELD_LABELS = [
        'preferred_course' => 'Preferred course', 'qualification_level' => 'Qualification level',
        'preferred_city' => 'Preferred city', 'preferred_intake' => 'Preferred intake',
        'english_test_taken' => 'English test taken', 'english_test_type' => 'English test type',
        'english_test_date' => 'English test date', 'score_overall' => 'Overall score',
        'score_reading' => 'Reading', 'score_listening' => 'Listening', 'score_writing' => 'Writing',
        'score_speaking' => 'Speaking', 'level' => 'Qualification level', 'institution' => 'Institution',
        'field_of_study' => 'Field of study', 'start_date' => 'Start date', 'end_date' => 'End date',
        'average_marks' => 'Average marks', 'gap_explanation' => 'Study gap explanation',
    ];

    private const PROFILE_UPDATE_TITLES = [
        'lead.crm_payment_recorded' => 'Payment recorded',
        'lead.crm_agreement_services' => 'Agreement services updated',
        'lead.crm_agreement_signed' => 'Agreement signed',
        'lead.crm_proposal_verified' => 'Proposal verified',
        'lead.crm_proposal_approved' => 'Proposal approved',
        'lead.crm_agreement_verified' => 'Agreement verified',
        'lead.crm_agreement_approved' => 'Agreement approved',
        'lead.crm_proposal_changes' => 'Proposal changes requested',
        'lead.crm_agreement_changes' => 'Agreement changes requested',
        'lead.crm_files_uploaded' => 'File uploaded',
        'lead.crm_assessment_updated' => 'Assessment updated',
        'lead.crm_personal_information_updated' => 'Personal information updated',
        'lead.crm_employment_finances_updated' => 'Employment & finances updated',
        'lead.crm_education_preferences_updated' => 'Education preferences updated',
        'lead.crm_study_plan_deleted' => 'Study plan deleted',
        'lead.crm_education_record_deleted' => 'Education record deleted',
        'lead.crm_program_note_added' => 'Program note added',
        'lead.crm_program_note_edited' => 'Program note edited',
        'lead.crm_study_plan_added' => 'Study plan added',
        'lead.crm_education_record_added' => 'Education record added',
        'lead.crm_education_record_updated' => 'Education record updated',
        'lead.crm_study_plan_updated' => 'Study plan updated',
        'lead.crm_education_history_updated' => 'Education history updated',
    ];

    private const PORTALS = ['Education', 'Immigration', 'English', 'Accommodation'];

    private const CONTACT_FIELDS = [
        'email' => 'Email', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'country' => 'Country of residence',
    ];

    private const PORTAL_FIELDS = [
        ['school' => 'School', 'course' => 'Preferred course', 'intake' => 'Intake date'],
        ['visa' => 'Visa type', 'priority' => 'Case priority', 'lodged' => 'Lodgement date'],
        ['test' => 'English test', 'score' => 'Overall score'],
    ];

    private const LUVEP_FIELDS = [
        'first_name' => 'First name', 'middle_name' => 'Middle name', 'last_name' => 'Last name',
        'email' => 'Email', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'residence_country' => 'Country of residence',
        'stage' => 'Lead stage', 'status' => 'Lead status', 'source' => 'Inquiry source',
        'is_student' => 'Education assignment', 'is_immigration_case' => 'Immigration assignment',
        'is_english_student' => 'English assignment', 'is_accommodation_client' => 'Accommodation assignment',
        'education_stage' => 'Education stage', 'immigration_stage' => 'Immigration stage', 'english_stage' => 'English stage',
        'student_school' => 'Education · School', 'preferred_course' => 'Education · Preferred course',
        'preferred_intake' => 'Education · Intake date', 'inz_visa_type' => 'Immigration · Visa type',
        'immigration_priority' => 'Immigration · Case priority', 'inz_lodged_at' => 'Immigration · Lodgement date',
        'english_test_type' => 'English · English test', 'english_test_overall_score' => 'English · Overall score',
    ];

    public function customFieldLabels(array $previous, array $next): array
    {
        $labels = [];
        foreach ([$previous, $next] as $catalog) {
            foreach (self::PORTALS as $index => $portal) {
                foreach ($catalog[$index] ?? [] as $definition) {
                    if (is_string($definition['key'] ?? null) && is_string($definition['label'] ?? null)) {
                        $labels[$definition['key']] = $portal.' · '.mb_substr($definition['label'], 0, 100);
                    }
                }
            }
        }

        return $labels;
    }

    public function record(array $before, array $after, array $previous, array $next, array $stages, array $customLabels): ?array
    {
        $old = $this->snapshot($before, $previous, $stages, $customLabels);
        $new = $this->snapshot($after, $next, $stages, $customLabels);
        $changes = [];
        foreach ($new as $key => $field) {
            if ($old[$key]['value'] !== $field['value']) {
                $changes[$key] = ['label' => $field['label'], 'old' => $old[$key]['value'], 'new' => $field['value']];
            }
        }
        $previousProgramId = $before['educationProgram']['id'] ?? null;
        $newProgramId = $after['educationProgram']['id'] ?? null;
        if ($previousProgramId === $newProgramId) {
            unset($changes['education.program']);
        } else {
            unset($changes['portal.0.course'], $changes['portal.0.school']);
            if (! isset($changes['education.program'])) {
                $changes['education.program'] = [
                    'label' => 'Education program',
                    'old' => $old['education.program']['value'].($previousProgramId ? ' (#'.$previousProgramId.')' : ''),
                    'new' => $new['education.program']['value'].' (#'.$newProgramId.')',
                ];
            }
        }
        if ($changes === []) {
            return null;
        }

        return $this->event(ActivityLog::record(self::ACTION, [
            'entity_type' => Lead::class,
            'entity_id' => $after['dbId'],
            'description' => 'Lead updated in Unified CRM',
            'changes' => $changes,
        ]), $changes);
    }

    public function assessmentUpdated(Lead $lead): array
    {
        return $this->recordProfileUpdate($lead, 'lead.crm_assessment_updated');
    }

    public function personalInformationUpdated(Lead $lead): array
    {
        return $this->recordProfileUpdate($lead, 'lead.crm_personal_information_updated');
    }

    public function employmentFinancesUpdated(Lead $lead): array
    {
        return $this->recordProfileUpdate($lead, 'lead.crm_employment_finances_updated');
    }

    public function educationPreferencesUpdated(Lead $lead): array
    {
        return $this->recordProfileUpdate($lead, 'lead.crm_education_preferences_updated');
    }

    public static function educationRecordName(string $section, array $fields): string
    {
        return $section === 'studyPlans'
            ? (($fields['preferred_course'] ?? null) ?: 'Study plan')
            : (implode(' · ', array_filter([$fields['level'] ?? null, $fields['institution'] ?? null])) ?: 'Education record');
    }

    public function educationRecordSaved(Lead $lead, string $section, int $recordId, string $recordName, ?array $before, array $after): ?array
    {
        $changes = [];
        foreach (self::EDUCATION_FIELD_LABELS as $field => $label) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old !== $new) {
                $changes[] = ['field' => $field, 'label' => $label, 'old' => $old, 'new' => $new];
            }
        }
        if ($before !== null && $changes === []) {
            return null;
        }

        $actions = $before === null ? self::EDUCATION_ADD_ACTIONS : self::EDUCATION_EDIT_ACTIONS;

        return $this->recordProfileUpdate($lead, $actions[$section], [
            'record_name' => $recordName,
            'education_record' => ['section' => $section, 'id' => $recordId],
            'previous_record_name' => $before !== null ? self::educationRecordName($section, $before) : null,
        ], $changes);
    }

    public function educationRecordDeleted(Lead $lead, string $section, string $recordName): array
    {
        return $this->recordProfileUpdate($lead, self::EDUCATION_DELETE_ACTIONS[$section], ['record_name' => $recordName]);
    }

    public function programNoteSaved(Lead $lead, int $program, string $noteId, ?string $old, string $new): array
    {
        $title = \App\Models\Program::whereKey($program)->value('title') ?: 'Program #'.$program;

        return $this->recordProfileUpdate($lead, $old === null ? 'lead.crm_program_note_added' : 'lead.crm_program_note_edited', [
            'record_name' => $title, 'program_id' => $program, 'note_id' => $noteId,
        ], [
            'body' => ['label' => $noteId === 'verification' ? 'Verification note' : 'Program note', 'old' => $old, 'new' => $new],
        ]);
    }

    public function paymentRecorded(Lead $lead, array $invoice, array $receipt): array
    {
        $money = fn ($cents) => $invoice['currency'].' '.number_format($cents / 100, 2);
        return $this->recordProfileUpdate($lead, 'lead.crm_payment_recorded', [
            'record_name' => $invoice['number'].' · '.$money($receipt['amount']).' · '.$receipt['method'].' · '.$receipt['date'],
            'payment_id' => $receipt['id'], 'invoice_id' => $invoice['id'],
        ], [['label' => 'Outstanding', 'old' => $money($invoice['outstanding']),
            'new' => $money($invoice['outstanding'] - $receipt['amount'])]]);
    }

    public function agreementServicesChanged(Lead $lead, array $row, array $services): array
    {
        return $this->recordProfileUpdate($lead, 'lead.crm_agreement_services', [
            'record_name' => $row['filename'] ?? $row['title'], 'agreement_key' => $row['serviceKey'],
        ], [['label' => 'Related services', 'old' => implode(', ', $row['services']), 'new' => implode(', ', $services)]]);
    }

    public function submissionReviewed(Lead $lead, string $kind, string $oldStatus, string $decision, ?string $snapshot = null): array
    {
        $proposal = $kind === 'proposal';
        $review = $proposal ? $lead->proposal_review : $lead->consultancy_review;
        $outcome = $decision === 'changes' ? 'changes' : $review['status'];
        if ($proposal) {
            $titles = \App\Models\Program::whereIn('id', $lead->proposed_program_ids)->pluck('title', 'id');
            $name = collect($lead->proposed_program_ids)->map(fn ($id) => $titles[$id])->implode(' · ');
        } else {
            $name = $review['scenario_label'] ?? ConsultancyReviewService::scenarioLabel($review['scenario']);
        }
        return $this->recordProfileUpdate($lead, "lead.crm_{$kind}_{$outcome}", [
            'approval_pdf' => $snapshot,
            'record_name' => $name.($outcome === 'approved' ? ' · No email sent' : ''),
        ], [[
            'label' => 'Review status',
            'old' => ucfirst($oldStatus),
            'new' => $outcome === 'changes' ? 'Changes requested' : ucfirst($outcome),
        ]]);
    }

    public function documentReviewed(Lead $lead, bool $group, string $key, string $name, string $old, string $new): array
    {
        $action = $group ? 'lead.crm_section_status' : 'lead.crm_requirement_status';

        return $this->documentEvent(ActivityLog::record($action, [
            'entity_type' => Lead::class, 'entity_id' => $lead->id,
            'description' => self::DOCUMENT_TITLES[$action].' in Unified CRM',
            'properties' => ['key' => $key],
            'changes' => [['label' => $name, 'old' => $old, 'new' => $new]],
        ]));
    }

    private function documentEvent(ActivityLog $log): array
    {
        $event = $this->event($log, $log->changes);
        $event['title'] = self::DOCUMENT_TITLES[$log->action];
        if ($log->action === 'lead.crm_requirement_status') {
            $event['checklistKey'] = $log->properties['key'] ?? null;
        }

        return $event;
    }

    public function filesUploaded(Lead $lead, string $batch, int $count): array
    {
        return $this->profileEvent(ActivityLog::record('lead.crm_files_uploaded', [
            'entity_type' => Lead::class,
            'entity_id' => $lead->id,
            'description' => 'Files uploaded in Unified CRM',
            'properties' => ['upload_batch' => $batch, 'file_count' => $count],
        ]));
    }

    public function fileChanged(LeadDocument $file, string $action, array $changes = []): array
    {
        return $this->fileEvent(ActivityLog::record($action, [
            'entity_type' => Lead::class,
            'entity_id' => $file->lead_id,
            'description' => self::FILE_UPDATE_TITLES[$action].' in Unified CRM',
            'properties' => ['filename' => $file->original_name, 'document_id' => $file->id],
            'changes' => $changes,
        ]));
    }

    private function fileEvent(ActivityLog $log): array
    {
        return array_replace($this->event($log, $log->changes ?? []), [
            'title' => self::FILE_UPDATE_TITLES[$log->action],
            'filename' => $log->properties['filename'],
            'fileId' => $log->properties['document_id'] ?? null,
        ]);
    }

    public function fileUploadEvent(Lead $lead, string $batch): ?array
    {
        $log = ActivityLog::where('entity_type', Lead::class)->where('entity_id', $lead->id)
            ->where('action', 'lead.crm_files_uploaded')->where('properties->upload_batch', $batch)->first();

        return $log ? $this->profileEvent($log) : null;
    }

    private function recordProfileUpdate(Lead $lead, string $action, array $properties = [], array $changes = []): array
    {
        return $this->profileEvent(ActivityLog::record($action, [
            'entity_type' => Lead::class,
            'entity_id' => $lead->id,
            'description' => self::PROFILE_UPDATE_TITLES[$action].' in Unified CRM',
            'properties' => $properties ?: null,
            'changes' => $changes ?: null,
        ]));
    }

    public function recordSignature(\App\Models\LeadDocument|\App\Models\Agreement $record): void
    {
        $document = $record instanceof \App\Models\LeadDocument;
        $field = $document ? 'client_signed_at' : 'signed_at';
        if (! $record->wasChanged($field) || ! $record->$field || $record->getRawOriginal($field)
            || ! $record->lead_id) {
            return;
        }
        if ($document && ((! $record->isEducationAgreement() && ! $record->isClientSharedWrittenAgreement())
            || isset($record->notes['staff_signature_upload']))) {
            return;
        }

        ActivityLog::record('lead.crm_agreement_signed', [
            'entity_type' => Lead::class, 'entity_id' => $record->lead_id,
            'user_id' => null, 'actor_role' => 'client',
            'actor_name' => ($document ? $record->client_signer_name : $record->signer_name) ?: 'Client',
            'description' => 'Agreement signed',
            'properties' => [
                'record_name' => $document ? $record->original_name : $record->title,
                'record_type' => $document ? 'document' : 'agreement',
                'record_id' => $record->id,
                'signed_at' => $record->$field->toJSON(),
            ],
        ]);
    }

    private function profileEvent(ActivityLog $log, bool $includeProfileDetails = true): array
    {
        $event = array_replace($this->event($log, $includeProfileDetails ? ($log->changes ?? []) : []), ['title' => self::PROFILE_UPDATE_TITLES[$log->action]]);
        if (in_array($log->action, ['lead.crm_program_note_added', 'lead.crm_program_note_edited'], true)) {
            $event['kind'] = 'note';
            $event['recordAdded'] = $log->action === 'lead.crm_program_note_added';
            if ($includeProfileDetails && isset($log->properties['program_id'], $log->properties['note_id'])) {
                $event['programNote'] = [
                    'programId' => $log->properties['program_id'],
                    'noteId' => $log->properties['note_id'],
                ];
            }
        }
        if ($log->action === 'lead.crm_agreement_signed') {
            $event['signedAt'] = $event['at'] = $log->properties['signed_at'];
        }
        if ($log->action === 'lead.crm_files_uploaded') {
            $count = (int) $log->properties['file_count'];
            $event['title'] = $count === 1 ? 'File uploaded' : 'Files uploaded';
            $event['uploadBatch'] = $log->properties['upload_batch'];
            $event['text'] = $count.($count === 1 ? ' file' : ' files').' added to Files and proposals.';
        }

        if (in_array($log->action, self::EDUCATION_DELETE_ACTIONS, true)) {
            $event['recordDeleted'] = true;
            if ($includeProfileDetails && isset($log->properties['record_name'])) {
                $event['text'] = $log->properties['record_name'];
            }
        }
        if (in_array($log->action, self::EDUCATION_ADD_ACTIONS, true)) {
            $event['recordAdded'] = true;
        }
        if ($includeProfileDetails && !isset($event['recordDeleted']) && isset($log->properties['record_name'])) {
            $event['recordName'] = $log->properties['record_name'];
            if ($log->action === 'lead.crm_payment_recorded') {
                $event['invoiceId'] = $log->properties['invoice_id'] ?? null;
            }
            if (in_array($log->action, ['lead.crm_proposal_approved', 'lead.crm_agreement_approved'], true)) {
                $event['recordName'] = Str::beforeLast($event['recordName'], ' · No email sent');
                $event['noEmail'] = str_ends_with($log->properties['record_name'], ' · No email sent');
                $event['approvalPdfUrl'] = route('unified-crm.proposal-preview', [
                    'lead' => $log->entity_id, 'record' => 'approval-'.$log->id,
                ], false);
                $event['approvalFilename'] = $log->action === 'lead.crm_agreement_approved'
                    ? 'Approved agreement.pdf'
                    : (isset($log->properties['approval_pdf']) ? 'Approved study proposal.pdf' : 'Approved study proposal — Reconstructed.pdf');
            }
            if (isset($log->properties['education_record'])) {
                $event['educationRecord'] = $log->properties['education_record'];
            }
        }

        return $event;
    }

    private function snapshot(array $person, array $metadata, array $stages, array $customLabels): array
    {
        $work = (array) $person['work'];
        $values = [
            'relationship' => ['label' => 'Relationship', 'value' => $metadata['stage'] ?? $person['stage']],
            'services' => ['label' => 'Services', 'value' => array_values(array_intersect_key(self::PORTALS, $work))],
        ];
        $program = $person['educationProgram'] ?? null;
        $course = ((array) $person['portalData'])[0]['course'] ?? null;
        $values['education.program'] = [
            'label' => 'Education program',
            'value' => $program ? implode(' · ', array_filter([$program['title'], $program['school']])) : $this->value($course),
        ];
        foreach (self::CONTACT_FIELDS as $key => $label) {
            $values[$key] = ['label' => $label, 'value' => $this->value($person['details'][$key] ?? null)];
        }
        foreach (self::PORTALS as $index => $portal) {
            $values['stage.'.$index] = ['label' => $portal.' stage', 'value' => $stages[$index][$work[$index] ?? -1] ?? null];
            foreach (self::PORTAL_FIELDS[$index] ?? [] as $key => $label) {
                $values['portal.'.$index.'.'.$key] = [
                    'label' => $portal.' · '.$label,
                    'value' => $this->value(((array) $person['portalData'])[$index][$key] ?? null),
                ];
            }
        }
        foreach ($customLabels as $key => $label) {
            $values['custom.'.$key] = ['label' => $label, 'value' => $this->value($metadata['customFieldValues'][$key] ?? null)];
        }

        return $values;
    }

    private function value(mixed $value): mixed
    {
        if (is_scalar($value) && $value !== '') {
            return $value;
        }

        if (is_array($value) && array_is_list($value)) {
            return array_values(array_filter($value, 'is_scalar')) ?: null;
        }

        return null;
    }

    public function history(array $leadIds, bool $includeProfileDetails = false): array
    {
        if ($leadIds === []) {
            return [];
        }

        $actions = [self::ACTION, 'lead.updated', 'lead.crm_created', ...array_keys(self::PROFILE_UPDATE_TITLES)];
        if ($includeProfileDetails) {
            $actions = [...$actions, ...array_keys(self::FILE_UPDATE_TITLES), ...array_keys(self::DOCUMENT_TITLES)];
        }

        $logs = ActivityLog::query()
            ->whereIn('action', $actions)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $linked) => $linked->where('entity_type', Lead::class)->whereIntegerInRaw('entity_id', $leadIds))
                ->orWhere('properties->subject_type', 'Lead'))
            ->orderByDesc('id');

        $ids = array_fill_keys($leadIds, true);
        $history = [];
        $educationActivity = [];
        $signatures = [];
        $reviews = [];
        $educationSections = array_merge(
            array_flip(self::EDUCATION_ADD_ACTIONS),
            array_flip(self::EDUCATION_EDIT_ACTIONS),
            array_flip(self::EDUCATION_DELETE_ACTIONS),
            ['lead.crm_education_history_updated' => 'educationHistory'],
        );
        foreach ($logs->cursor() as $log) {
            $id = $log->entity_id ?? $log->properties['subject_id'] ?? null;
            if (! isset($ids[$id])) {
                continue;
            }

            if ($log->action === 'lead.crm_created') {
                $history[$id][] = $this->created($log);
                continue;
            }
            if (isset(self::PROFILE_UPDATE_TITLES[$log->action])) {
                $event = $this->profileEvent($log, $includeProfileDetails);
                if ($includeProfileDetails && isset($event['signedAt'], $log->properties['record_type'], $log->properties['record_id'])) {
                    $signatures[$log->properties['record_type']][$log->properties['record_id']][] = [$id, count($history[$id] ?? [])];
                }
                if (preg_match('/^lead\.crm_(proposal|agreement)_(verified|approved|changes)$/', $log->action, $match)) {
                    $key = $match[1] === 'proposal' ? 'proposal_review' : 'consultancy_review';
                    $reviews[$id][$key] = [$log->user_id, $log->created_at->timestamp];
                }
                if ($event['kind'] === 'note') {
                    $reviews[$id]['proposed_program_meta'] = [$log->user_id, $log->created_at->timestamp];
                }
                $section = $educationSections[$log->action] ?? null;
                if ($includeProfileDetails && $section && isset($log->properties['record_name'])) {
                    $educationActivity[$id][$section][count($history[$id] ?? [])] = [
                        'name' => $log->properties['record_name'],
                        'previousName' => $log->properties['previous_record_name'] ?? null,
                        'time' => $log->created_at->timestamp,
                    ];
                }
                $history[$id][] = $event;
                continue;
            }
            if (isset(self::DOCUMENT_TITLES[$log->action])) {
                $history[$id][] = $this->documentEvent($log);
                continue;
            }
            if (isset(self::FILE_UPDATE_TITLES[$log->action])) {
                $history[$id][] = $this->fileEvent($log);
                continue;
            }
            $changes = $log->action === self::ACTION ? $log->changes : $this->classicChanges($log);
            // The lead observer also logs these decisions. Keep independent changes
            // (such as the pipeline stage) but hide duplicate review bookkeeping.
            if ($log->action === 'lead.updated' && isset($reviews[$id])) {
                foreach ($reviews[$id] as $key => $stamp) {
                    if (isset($changes[$key]) && $stamp === [$log->user_id, $log->created_at->timestamp]) {
                        unset($reviews[$id][$key], $changes[$key], $changes['last_activity_at'],
                            $changes['last_activity_desc'], $changes['last_activity_by']);
                    }
                }
            }
            if ($changes) {
                $history[$id][] = $this->event($log, $changes);
            }
        }

        $this->linkLegacyEducationRecords($history, $educationActivity);
        $this->linkSignedPdfs($history, $signatures);

        return $history;
    }

    private function linkSignedPdfs(array &$history, array $signatures): void
    {
        foreach (['document' => LeadDocument::class, 'agreement' => \App\Models\Agreement::class] as $type => $model) {
            if (empty($signatures[$type])) {
                continue;
            }
            $records = $model::whereIntegerInRaw('id', array_keys($signatures[$type]))->get();
            foreach ($records as $record) {
                if ($record instanceof LeadDocument) {
                    if (! $record->isEducationAgreement() && ! $record->isClientSharedWrittenAgreement()) {
                        continue;
                    }
                    $signed = $record->client_signed_at;
                    $path = $record->file_path;
                } else {
                    $signed = $record->signed_at;
                    $path = $record->signed_pdf_path;
                }
                if (! $signed || ! $path || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
                    continue;
                }
                foreach ($signatures[$type][$record->id] as [$leadId, $index]) {
                    if ((int) $record->lead_id !== (int) $leadId
                        || $signed->timestamp !== strtotime($history[$leadId][$index]['signedAt'])) {
                        continue;
                    }
                    $history[$leadId][$index]['signedPdfUrl'] = route('unified-crm.proposal-preview', [
                        'lead' => $leadId, 'record' => "signed-{$type}-{$record->id}",
                    ], false);
                }
            }
        }
    }

    private function linkLegacyEducationRecords(array &$history, array $educationActivity): void
    {
        foreach (['studyPlans' => LeadStudyPlan::class, 'educationHistory' => LeadEducationExp::class] as $section => $model) {
            $leadIds = [];
            foreach ($educationActivity as $leadId => $sections) {
                foreach (array_keys($sections[$section] ?? []) as $index) {
                    $event = $history[$leadId][$index];
                    if (isset($event['recordName']) && ! isset($event['educationRecord'])) {
                        $leadIds[] = $leadId;
                        break;
                    }
                }
            }
            if ($leadIds === []) {
                continue;
            }

            $nameFields = $section === 'studyPlans'
                ? ['preferred_course' => 'Preferred course']
                : ['level' => 'Qualification level', 'institution' => 'Institution'];
            $records = $model::query()->whereIntegerInRaw('lead_id', $leadIds)
                ->get(['id', 'lead_id', 'created_at', ...array_keys($nameFields)])->groupBy('lead_id');

            foreach ($leadIds as $leadId) {
                $candidates = ($records->get($leadId) ?? collect())->keyBy('id')->map(fn ($record) => [
                    'fields' => $record->only(array_keys($nameFields)),
                    'createdAt' => $record->created_at?->timestamp,
                ])->all();
                $blockedNames = [];

                // Work backwards so names from an earlier entry can follow a later rename.
                foreach ($educationActivity[$leadId][$section] as $index => $metadata) {
                    $event = $history[$leadId][$index];
                    $name = $metadata['name'];
                    if (isset($event['recordDeleted'])) {
                        $blockedNames[$name] = true;
                        continue;
                    }

                    $recordId = $event['educationRecord']['id'] ?? null;
                    if ($recordId === null) {
                        $matches = array_filter($candidates, fn ($candidate) => $candidate['createdAt'] !== null
                            && $candidate['createdAt'] <= $metadata['time']
                            && self::educationRecordName($section, $candidate['fields']) === $name);
                        if (count($matches) === 1 && ! isset($blockedNames[$name])) {
                            $recordId = array_key_first($matches);
                            $history[$leadId][$index]['educationRecord'] = ['section' => $section, 'id' => $recordId];
                        } else {
                            // An uncertain rename makes the earlier names uncertain as well.
                            foreach ($matches as $candidate) {
                                $previous = $this->rewindEducationName($candidate['fields'], $event['changes'], $nameFields);
                                $blockedNames[self::educationRecordName($section, $previous)] = true;
                            }
                            continue;
                        }
                    }

                    if (isset($event['recordAdded'])) {
                        unset($candidates[$recordId]);
                    } elseif (isset($candidates[$recordId])) {
                        $candidates[$recordId]['fields'] = $this->rewindEducationName(
                            $candidates[$recordId]['fields'], $event['changes'], $nameFields,
                        );
                    } else {
                        $blockedNames[$name] = true;
                        if ($metadata['previousName'] !== null) {
                            $blockedNames[$metadata['previousName']] = true;
                        }
                    }
                }
            }
        }
    }

    private function rewindEducationName(array $fields, array $changes, array $nameFields): array
    {
        $keys = array_flip($nameFields);
        foreach ($changes as $change) {
            if (isset($keys[$change['label']])) {
                $fields[$keys[$change['label']]] = $change['old'];
            }
        }

        return $fields;
    }

    private function classicChanges(ActivityLog $log): array
    {
        $changes = [];
        foreach ($log->properties['changes'] ?? $log->changes ?? [] as $key => $change) {
            if (! isset(self::LUVEP_FIELDS[$key])) {
                $changes[$key] = ['label' => Str::headline($key), 'privateValues' => true];
                continue;
            }

            $changes[$key] = [
                'label' => self::LUVEP_FIELDS[$key],
                'old' => $this->value($change['old'] ?? null),
                'new' => $this->value($change['new'] ?? null),
            ];
        }

        return $changes;
    }

    public function created(ActivityLog $log): array
    {
        return array_replace($this->event($log, []), [
            'title' => 'Lead created',
            'text' => 'Added to Unassigned leads',
        ]);
    }

    private function event(ActivityLog $log, array $changes): array
    {
        return [
            'id' => 'lead-activity-'.$log->id,
            'kind' => 'update',
            'title' => 'Lead updated',
            'actor' => $log->actor_role === 'tracker' ? 'Contact via Luvep' : ($log->actor_name ?: 'System'),
            'at' => $log->created_at->toJSON(),
            'changes' => array_values($changes),
        ];
    }
}
