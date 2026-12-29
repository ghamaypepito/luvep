<?php

namespace App\Services\Immigration;

use App\Http\Controllers\Concerns\SyncsIntakeToCase;
use App\Models\{Assessment, CaseVifLink, FamilyIntake, Lead, PreScreening, ResidentIntake, StudentIntake, VisitorIntake, WorkIntake};
use App\Support\AssessmentFormSchema;
use Illuminate\Database\Eloquent\Model;

/** Resolve existing source records without copying files or rewriting case ownership. */
class CaseSubmittedAssessments
{
    private const LABELS = [
        'free' => 'Free Assessment',
        'resident' => 'Resident Visa Assessment',
        'work' => 'Work Visa Assessment',
        'student' => 'Student Visa Assessment',
        'visitor' => 'Visitor Visa Assessment',
        'family' => 'Family Visa Assessment',
    ];

    private const INTAKES = [
        ResidentIntake::class, WorkIntake::class, StudentIntake::class, VisitorIntake::class, FamilyIntake::class,
    ];

    private ?AssessmentCaseLink $links = null;

    public function forCase(Lead $case, CaseChecklistService $checklist): array
    {
        $expected = AssessmentFormSchema::typeForClass(
            CaseAssessmentDraft::intakeClass($checklist->resolveVisaType($case), $case->inz_visa_type) ?? ''
        );
        $conversions = PreScreening::query()
            ->whereIn('subject_type', [...self::INTAKES, Lead::class])
            ->where(fn ($q) => $q->where('converted_lead_id', $case->id)
                ->orWhere(fn ($q) => $q->whereNull('converted_lead_id')->where('lead_id', $case->id)))
            ->get();

        $email = mb_strtolower(trim((string) $case->email));
        $paired = Assessment::with('intakeable')->where(function ($query) use ($case, $email, $conversions) {
            $query->whereKey((int) $case->assessment_id);
            if ($email !== '') {
                $query->orWhereRaw('LOWER(TRIM(applicant_email)) = ?', [$email]);
            }
            foreach ($conversions->whereIn('subject_type', self::INTAKES)->groupBy('subject_type') as $type => $rows) {
                $query->orWhere(fn ($q) => $q->where('intakeable_type', $type)->whereIn('intakeable_id', $rows->pluck('subject_id')));
            }
        })->get();

        $forms = [];
        $review = false;
        $pairedSources = [];
        $identity = SyncsIntakeToCase::caseSyncIdentityKey($case->email, $case->dob);

        foreach ($paired as $assessment) {
            $source = $assessment->intakeable;
            $type = $source ? AssessmentFormSchema::typeForClass($source::class) : null;
            if (! $type) {
                continue;
            }

            $pairedSources[$source::class.':'.$source->id] = true;
            if (! $this->submitted($source) || strcasecmp((string) $assessment->status, 'draft') === 0) {
                continue;
            }

            $hasLink = (int) $case->assessment_id === $assessment->id
                || $conversions->contains(fn ($p) => $p->subject_type === $source::class && (int) $p->subject_id === $source->id);
            $identityMatch = $identity !== null && $identity === SyncsIntakeToCase::caseSyncIdentityKey($source->email, $source->dob);
            if (! $hasLink && ! ($identityMatch && $type === $expected)) {
                continue;
            }

            $link = ($this->links ??= new AssessmentCaseLink)->resolve($source, $assessment);
            if ($link['explicit_vif_link'] ?? false) {
                continue;
            }
            if ($link['case_id'] !== $case->id) {
                $review = $review || $hasLink || $link['conversion_blocked'];
                continue;
            }
            // A duplicated FK, even on a deleted case, needs source verification.
            if (Lead::withTrashed()->where('assessment_id', $assessment->id)->whereKeyNot($case->id)->exists()) {
                $review = true;
                continue;
            }

            $forms[$type.':'.$source->id] = $this->describe($source, $type, (int) $case->assessment_id === $assessment->id);
        }

        foreach ($conversions as $conversion) {
            $class = $conversion->subject_type;
            if (isset($pairedSources[$class.':'.$conversion->subject_id])) {
                continue;
            }
            $source = $class::find($conversion->subject_id);
            if (! $source || ! $this->submitted($source)) {
                continue;
            }
            if ($source instanceof Lead && ! $this->isFreeSource($source)) {
                continue;
            }
            if ($source->is($case)) {
                // Free assessments can be converted in place on the original lead.
                continue;
            }
            $link = ($this->links ??= new AssessmentCaseLink)->resolve($source, null);
            if ($link['explicit_vif_link'] ?? false) {
                continue;
            }
            if ($link['case_id'] !== $case->id) {
                $review = true;
                continue;
            }
            $type = $source instanceof Lead ? 'free' : AssessmentFormSchema::typeForClass($class);
            $forms[$type.':'.$source->id] = $this->describe($source, $type, false);
        }

        if ($this->isFreeSource($case) && $this->submitted($case)) {
            $conversion = PreScreening::where('subject_type', $case->getMorphClass())
                ->where('subject_id', $case->id)->first();
            if ($conversion?->converted_lead_id && (int) $conversion->converted_lead_id !== $case->id) {
                $review = true;
            } else {
                $forms['free:'.$case->id] = $this->describe($case, 'free', false);
            }
        }

        $workflow = app(CaseVifWorkflow::class);
        foreach (CaseVifLink::where('lead_id', $case->id)->whereNotNull('submitted_at')->get() as $link) {
            $target = $workflow->target($case, $link->dependent_id);
            $source = $workflow->source($link->source_type, $link->source_id);
            if (! $target || (int) $target['visa']->id !== $link->visa_type_id || ! $source
                || ! $workflow->submitted($source) || AssessmentCaseLink::hasApplicantConflict($source, $target['identity'])) {
                $review = true;
                continue;
            }
            $type = $link->source_type;
            $forms[$type.':'.$source->id] = array_replace($this->describe($source, $type, true), [
                'submitted_at' => $link->submitted_at->toIso8601String(),
                'applicant' => $workflow->summary($target)['applicant'], 'visa' => $target['visa']->name,
                'dependent_id' => $link->dependent_id,
            ]);
        }

        $forms = collect($forms)->sortByDesc(fn (array $form) => [$form['linked'], $form['submitted_at'], $form['id']])->values();
        return [
            'matching' => $expected ? $forms->first(fn ($form) => $form['type'] === $expected && ! isset($form['dependent_id'])) : null,
            'forms' => $forms->all(),
            'review' => $review,
        ];
    }

    private function submitted(Model $source): bool
    {
        if ($source instanceof Lead) {
            return in_array(strtolower((string) $source->status), ['submitted', 'engaged', 'completed'], true)
                || (bool) $source->declaration_accepted && strcasecmp((string) $source->status, 'draft') !== 0;
        }

        return in_array(strtolower((string) $source->status), ['submitted', 'engaged', 'completed', 'approved', 'declined'], true);
    }

    private function isFreeSource(Lead $lead): bool
    {
        return in_array($lead->source, ['free-assessment', 'education-enrolment'], true);
    }

    private function describe(Model $source, string $type, bool $linked): array
    {
        $base = "/portal/immigration/intakes/{$type}/{$source->id}";

        return [
            'type' => $type,
            'id' => $source->id,
            'source_label' => $source instanceof Lead && $source->source === 'education-enrolment'
                ? 'Education Enrolment Assessment' : self::LABELS[$type],
            'reference' => $source instanceof Lead ? $source->lead_id : $source->intake_id,
            // Same date used by the source Assessment screen for historical submissions.
            'submitted_at' => $source->created_at?->toIso8601String(),
            'linked' => $linked,
            'data_url' => $type === 'free' ? "/portal/immigration/assessments/free/{$source->id}/data" : $base.'/data',
            'preview_url' => $base.'/preview',
            'pdf_url' => $base.'/pdf',
            'word_url' => $base.'/word',
        ];
    }
}
