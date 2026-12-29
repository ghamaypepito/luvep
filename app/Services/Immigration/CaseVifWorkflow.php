<?php

namespace App\Services\Immigration;

use App\Models\{Assessment, CaseDependent, CaseVifLink, FamilyIntake, Lead, PreScreening, ResidentIntake, StudentIntake, User, VisaType, VisitorIntake, WorkIntake};
use App\Support\AssessmentFormSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CaseVifWorkflow
{
    public const SOURCES = [
        'free' => Lead::class, 'resident' => ResidentIntake::class, 'work' => WorkIntake::class,
        'student' => StudentIntake::class, 'visitor' => VisitorIntake::class, 'family' => FamilyIntake::class,
    ];

    public static function permitted(Request $request): bool
    {
        $user = $request->user();

        return $user?->is_active && ! $request->attributes->has('user_view_actor')
            && ($user->isAdmin() || $user->role === 'immigration' || in_array($user->role, User::IMMIGRATION_ROLES, true));
    }

    public function targets(Lead $case): array
    {
        $principal = $this->target($case, null);

        return array_values(array_filter([
            $principal ? $this->summary($principal) : null,
            ...CaseDependent::where('lead_id', $case->id)->with(['visaType', 'linkedLead'])->get()
                ->map(fn (CaseDependent $dependent) => $this->target($case, $dependent->id, $dependent))
                ->filter()->map(fn (array $target) => $this->summary($target))->all(),
        ]));
    }

    /** Every visa in a client's visa history has its own case. Dependants may have a separate visa on this case. */
    public function target(Lead $case, ?int $dependentId, ?CaseDependent $dependent = null): ?array
    {
        if ($dependentId !== null) {
            $dependent ??= CaseDependent::where('lead_id', $case->id)->find($dependentId);
            if (! $dependent) {
                return null;
            }
        }

        $visa = $dependentId !== null ? $dependent->visaType : app(CaseChecklistService::class)->resolveVisaType($case);
        $class = CaseAssessmentDraft::intakeClass($visa, $visa?->name);
        if (! $class) {
            return null;
        }

        $linked = $dependent?->canReadLinkedCase() ? $dependent->linkedLead : null;
        if ($dependent) {
            $identity = new Lead([
                'first_name' => $dependent->first_name ?: $linked?->first_name,
                'last_name' => $dependent->family_name ?: $linked?->last_name,
                'dob' => $dependent->dob ?: $linked?->dob,
                'passport_number' => $dependent->passport_number ?: $linked?->passport_number,
                'email' => $linked?->email,
                'phone' => $linked?->phone,
            ]);
        } else {
            $identity = $case;
        }

        return ['identity' => $identity, 'visa' => $visa, 'class' => $class, 'dependent_id' => $dependentId];
    }

    public function summary(array $target): array
    {
        return [
            'dependent_id' => $target['dependent_id'],
            'applicant' => trim($target['identity']->first_name.' '.$target['identity']->last_name),
            'visa_type_id' => $target['visa']->id,
            'visa' => $target['visa']->name,
            'form_type' => AssessmentFormSchema::typeForClass($target['class']),
            'email' => $target['identity']->email,
        ];
    }

    public function source(string $type, int $id): ?Model
    {
        $class = self::SOURCES[$type] ?? null;

        return $class ? $class::find($id) : null;
    }

    public function byReference(string $type, string $reference): Model
    {
        $class = self::SOURCES[$type];
        $sources = $class::where($type === 'free' ? 'lead_id' : 'intake_id', trim($reference))->limit(2)->get();
        $this->require($sources->count() === 1, 'Enter a unique submitted assessment reference.');

        return $sources->first();
    }

    public function submitted(Model $source): bool
    {
        $status = strtolower((string) $source->status);
        if ($source instanceof Lead) {
            return in_array($source->source, ['free-assessment', 'education-enrolment'], true)
                && (in_array($status, ['submitted', 'engaged', 'completed'], true) || ($status !== 'draft' && $source->declaration_accepted));
        }

        return in_array($status, ['submitted', 'engaged', 'completed', 'approved', 'declined'], true);
    }

    public function verifySubmitted(Lead $case, array $target, Model $source, string $type): void
    {
        $this->require($this->submitted($source), 'Only submitted assessments can be linked.');
        $expectedClass = $target['class'];
        $this->require($type === 'free' || $source instanceof $expectedClass, 'This form is for a different visa category.');

        $identity = $target['identity'];
        $this->require(! AssessmentCaseLink::hasApplicantConflict($source, $identity), AssessmentCaseLink::APPLICANT_CONFLICT);
        $passport = Str::upper(trim((string) $source->passport_number));
        $knownPassport = Str::upper(trim((string) $identity->passport_number));
        $this->require($passport === '' || $knownPassport === '' || $passport === $knownPassport, AssessmentCaseLink::APPLICANT_CONFLICT);
        $passportMatches = $passport !== '' && $passport === $knownPassport;
        $dobMatches = $source->dob && $identity->dob && $source->dob->isSameDay($identity->dob);
        $normal = static fn ($value) => Str::lower(Str::squish((string) $value));
        $sameName = $normal($source->first_name) !== '' && $normal($source->last_name ?? $source->family_name) !== ''
            && $normal($source->first_name) === $normal($identity->first_name)
            && $normal($source->last_name ?? $source->family_name) === $normal($identity->last_name);
        $this->require(($sameName && ($dobMatches || $passportMatches)) || ($dobMatches && $passportMatches),
            'Confirm matching applicant identity using a birth date or passport before linking. Shared email alone cannot establish identity.');

        $assessments = Assessment::whereMorphedTo('intakeable', $source)->get();
        $this->require($assessments->count() <= 1 && ! $assessments->contains(fn ($assessment) => strtolower($assessment->status) === 'draft'),
            'This assessment has an ambiguous or draft source. Ask Support to review it.');
        $assessment = $assessments->first();
        $this->require($type === 'free' || ! $assessment?->visa_type_id || (int) $assessment->visa_type_id === (int) $target['visa']->id,
            'This assessment is recorded against a different visa. Ask Support to review the original record.');

        $allowedCase = $target['dependent_id'] === null ? $case->id : null;
        $hasForeignAssessment = $assessment && Lead::withTrashed()->where('assessment_id', $assessment->id)
            ->when($allowedCase, fn ($q) => $q->whereKeyNot($allowedCase))->exists();
        $pre = PreScreening::whereMorphedTo('subject', $source)->first();
        $existingCase = $pre?->converted_lead_id ?: ($pre?->lead_id && Lead::withTrashed()->immigrationCase()->whereKey($pre->lead_id)->exists() ? $pre->lead_id : null);
        $this->require(! $hasForeignAssessment && (! $existingCase || (int) $existingCase === $allowedCase)
            && (! $source instanceof Lead || ! $source->is_immigration_case || $source->id === $allowedCase),
            'This VIF already belongs to a different applicant or visa case. Ask Support to review the link.');
    }

    public function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['assessment' => $message]);
        }
    }
}
