<?php

namespace App\Services\Education;

use App\Models\Lead;

class VisaApplicationProgress
{
    public function currentStep(Lead $lead): ?int
    {
        $educationStep = match ($lead->education_stage) {
            'New Lead' => 1,
            'Pre-Screening Done' => 2,
            'For Proposal', 'Proposal Sent', 'Engagement Sent' => 3,
            'Goal Setting Done', 'School Enrolment', 'Conditional Offer', 'Unconditional Offer' => 4,
            'Endorsed to Immigration', 'Visa Lodged', 'For Relodgement' => 5,
            'Approved Visa', 'Declined Visa' => 6,
            'Started Course', 'Course Ongoing', 'Completed' => 7,
            default => null,
        };
        if ($educationStep === null || $lead->immigration_stage === 'Withdrawn') {
            return null;
        }

        // Education can start a new application after an earlier visa outcome.
        if ($lead->education_stage === 'For Relodgement') {
            return 5;
        }
        if ($lead->immigration_stage === 'Decline Visa') {
            return 6;
        }
        if ($educationStep === 7 || $lead->education_stage === 'Declined Visa') {
            return $educationStep;
        }

        return match ($lead->immigration_stage) {
            'Approved Visa' => 6,
            'Endorsed', 'For Agreement & Invoice', 'Agreement Sent', 'Agreement Signed',
            'Invoice Paid', 'Request to Lodge', 'Visa Lodged', 'Interim Visa Issued',
            'Request for Medical', 'Request for Information', 'RFI Responded', 'Approved in Principle' => 5,
            default => $educationStep,
        };
    }
}
