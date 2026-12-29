<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\PreScreening;
use App\Models\ResidentIntake;
use App\Services\Immigration\AssessmentCaseLink;
use App\Services\Immigration\CaseChecklistService;
use App\Services\Immigration\IntakeDocumentMigrator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairAssessmentUploadChecklist extends Command
{
    protected $signature = 'case:repair-assessment-checklist
        {--case= : Limit the scan to a case database ID}
        {--apply : Apply verified corrections after reviewing the dry run}';

    protected $description = 'Audit or repair checklist placement of uploaded visa assessment documents';

    public function handle(CaseChecklistService $checklists): int
    {
        $caseId = $this->option('case');
        if ($caseId !== null && (! ctype_digit($caseId) || (int) $caseId < 1)) {
            $this->error('Pass a positive case ID to --case.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $links = new AssessmentCaseLink;
        $query = Lead::query()->immigrationCase()
            ->where(fn ($query) => $query->whereNotNull('assessment_id')
                ->orWhereIn('id', PreScreening::query()->where('subject_type', (new ResidentIntake)->getMorphClass())
                    ->whereNotNull('converted_lead_id')->select('converted_lead_id')))
            ->with('assessment.intakeable', 'assessment.visaType');
        if ($caseId !== null) {
            $query->whereKey((int) $caseId);
        }
        $totals = ['matched' => 0, 'review' => 0, 'blocked' => 0];
        foreach ($query->lazyById() as $case) {
            $assessment = $case->assessment;
            $intake = $assessment?->intakeable;
            if (! $case->assessment_id) {
                $originals = PreScreening::query()
                    ->where('converted_lead_id', $case->id)
                    ->where('subject_type', (new ResidentIntake)->getMorphClass())
                    ->with('subject')->limit(2)->get();
                $intake = $originals->count() === 1 ? $originals->first()->subject : null;
            }
            if (! $intake || $assessment?->status === 'draft') {
                continue;
            }

            $link = $links->resolve($intake, $assessment);
            if ((int) $link['case_id'] !== $case->id) {
                $totals['blocked']++;
                $this->warn("Case #{$case->id}: ".$link['conversion_issue']);
                if ($link['conversion_issue'] === AssessmentCaseLink::APPLICANT_CONFLICT) {
                    $pre = PreScreening::whereMorphedTo('subject', $intake)->with('lead')->first();
                    foreach (['case' => $case, 'pre-screening lead' => $pre?->lead] as $label => $candidate) {
                        if ($candidate && ($field = AssessmentCaseLink::applicantConflictField($intake, $candidate))) {
                            $this->line("  Review the {$field} on the {$label}.");
                        }
                    }
                }

                continue;
            }
            if ($assessment?->visaType && $checklists->resolveVisaType($case)?->id !== $assessment->visaType->id) {
                $totals['blocked']++;
                $this->warn("Case #{$case->id}: visa checklist differs from the source assessment.");

                continue;
            }
            $result = DB::transaction(function () use ($case, $intake, $apply) {
                $locked = Lead::immigrationCase()->whereKey($case->id)->lockForUpdate()->first();
                if (! $locked || $locked->assessment_id !== $case->assessment_id
                    || $locked->inz_visa_type !== $case->inz_visa_type
                    || AssessmentCaseLink::hasApplicantConflict($intake, $locked)) {
                    return ['blocked' => 1];
                }
                $intakeResult = IntakeDocumentMigrator::repair($locked, (array) $intake->document_files, 'local', $apply);
                $leadResult = IntakeDocumentMigrator::repair($locked, IntakeDocumentMigrator::leadPaths($locked), 'public', $apply);

                return [
                    'matched' => $intakeResult['matched'] + $leadResult['matched'],
                    'review' => $intakeResult['review'] + $leadResult['review'],
                ];
            });
            foreach ($result as $label => $count) {
                $totals[$label] += $count;
            }
            if (array_sum($result) > 0) {
                $this->line("Case #{$case->id}: ".json_encode($result));
            }
        }
        $this->info(($apply ? 'Applied corrections' : 'Dry run').": {$totals['matched']} matched, {$totals['review']} uploads for review, {$totals['blocked']} cases blocked.");

        return self::SUCCESS;
    }
}
