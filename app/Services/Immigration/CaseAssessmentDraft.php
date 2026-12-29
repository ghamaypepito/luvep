<?php

namespace App\Services\Immigration;

use App\Models\{Assessment, FamilyIntake, Lead, ResidentIntake, StudentIntake, VisaType, VisitorIntake, WorkIntake};
use Illuminate\Support\Str;

class CaseAssessmentDraft
{
    public const PARTNER_WORKER_VISA = 'Partner of a Worker Work Visa';

    public static function isPartnerWorker(?VisaType $visa): bool
    {
        return $visa !== null && strcasecmp(trim($visa->name), self::PARTNER_WORKER_VISA) === 0;
    }

    public static function intakeClass(?VisaType $visa, ?string $visaName): ?string
    {
        return match (true) {
            self::isPartnerWorker($visa),
            \App\Support\AssessmentFormSchema::isNzPartnerResidence($visa, $visaName) => FamilyIntake::class,
            default => match (strtolower($visa?->category ?? '')) {
                'resident' => ResidentIntake::class,
                'work' => WorkIntake::class,
                'student' => StudentIntake::class,
                'visitor' => VisitorIntake::class,
                'family', 'partnership' => FamilyIntake::class,
                default => null,
            },
        };
    }

    /** The caller holds the case row lock and has checked its existing assessment link. */
    public function create(Lead $lead, VisaType $visa, string $intakeClass): Assessment
    {
        $assessment = $this->createForApplicant($lead, $visa, $intakeClass);
        $lead->forceFill(['assessment_id' => $assessment->id])->save();

        return $assessment;
    }

    /** Create a draft for a case-scoped request without replacing the current case assessment. */
    public function createForApplicant(Lead $lead, VisaType $visa, string $intakeClass): Assessment
    {
        $intake = $intakeClass::create([
            'intake_id' => 'CASE-'.Str::uuid(),
            'status' => 'Draft',
            'first_name' => $lead->first_name,
            $intakeClass === ResidentIntake::class ? 'last_name' : 'family_name' => $lead->last_name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'dob' => $lead->dob,
            ...($intakeClass === FamilyIntake::class && self::isPartnerWorker($visa)
                ? ['applying_as' => 'Partner', 'visa_type' => self::PARTNER_WORKER_VISA]
                : []),
        ]);

        return Assessment::create([
            'visa_type_id' => $visa->id,
            'intakeable_type' => $intakeClass,
            'intakeable_id' => $intake->id,
            'applicant_first_name' => $lead->first_name,
            'applicant_last_name' => $lead->last_name,
            'applicant_email' => $lead->email,
            'applicant_phone' => $lead->phone,
            'status' => 'draft',
            'payment_status' => 'pending',
        ]);
    }
}
