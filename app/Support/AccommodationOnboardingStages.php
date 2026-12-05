<?php

namespace App\Support;

use App\Models\EoiSubmission;

class AccommodationOnboardingStages
{
    public const STAGES = [
        'registration' => ['Registration / Leads', ['new', 'reviewed', 'declined']],
        'shortlisted' => ['Shortlisted', ['shortlisted']],
        'viewing_approved' => ['Approved to Book a Viewing', ['viewing_email_sent']],
        'viewing_booked' => ['Viewing Booked', ['viewing_booked']],
        'viewing_completed' => ['Viewing Completed', ['viewing_completed']],
        'proposal_agreement' => ['Proposal / Agreement Sent', ['post_viewing_followup', 'pre_tenancy_form_sent', 'pre_tenancy_form_completed', 'agreement_sent']],
        'agreement_signed' => ['Agreement Signed', ['agreement_signed']],
        'invoice_sent' => ['Move-In Cost Invoice Sent', ['invoice_sent']],
        'payment_confirmed' => ['Move-In Cost Payment Confirmed', ['payment_confirmed', 'moved_in']],
        'welcome_sent' => ['Welcome Email Sent', []],
    ];

    public static function options(): array
    {
        return collect(self::STAGES)->map(fn ($stage, $key) => ['id' => $key, 'label' => $stage[0]])->values()->all();
    }

    public static function label(EoiSubmission $submission): string
    {
        return self::STAGES[self::key($submission->status, (bool) $submission->welcome_email_sent_at)][0] ?? 'Not Proceeding';
    }

    public static function key(string $status, bool $welcomeSent): ?string
    {
        if ($welcomeSent) {
            return 'welcome_sent';
        }

        foreach (self::STAGES as $key => [, $statuses]) {
            if (in_array($status, $statuses, true)) {
                return $key;
            }
        }

        return null;
    }
}
