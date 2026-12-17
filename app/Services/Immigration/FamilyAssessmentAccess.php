<?php

namespace App\Services\Immigration;

use App\Models\Assessment;
use App\Models\Lead;
use App\Models\User;
use App\Support\AssessmentFormSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FamilyAssessmentAccess
{
    public function sharedCases(User $user, Lead $primary): Collection
    {
        if (! $primary->is_immigration_case || $user->role !== User::ROLE_LEAD || ! $user->is_active
            || $primary->portal_invitation_status !== 'accepted' || ! $this->matchesEmail($primary, $user)) {
            return new Collection;
        }

        return Lead::immigrationCase()
            ->where('family_assessment_user_id', $user->id)
            ->where('portal_invitation_status', 'accepted')
            ->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($user->email))])
            ->with(['assessment.intakeable'])
            ->orderBy('id')
            ->get();
    }

    /** Grant only explicitly selected, pending cases while the primary case is locked. */
    public function grant(User $user, Lead $primary, array $ids, int $approvedBy): void
    {
        if ($ids === []) {
            return;
        }
        if (! $primary->is_immigration_case || (int) $user->lead_id !== $primary->id
            || $user->role !== User::ROLE_LEAD || ! $user->is_active
            || $primary->portal_invitation_status !== 'accepted' || ! $this->matchesEmail($primary, $user)) {
            $this->invalid();
        }

        $cases = Lead::immigrationCase()->whereIn('id', $ids)->whereKeyNot($primary->id)->orderBy('id')->lockForUpdate()->get();
        if ($cases->count() !== count($ids)) {
            $this->invalid();
        }
        foreach ($cases as $case) {
            if (! $this->matchesEmail($case, $user) || $case->portalUser) {
                $this->invalid();
            }
            if ((int) $case->family_assessment_user_id === $user->id && $case->portal_invitation_status === 'accepted') {
                continue;
            }
            if ($case->family_assessment_user_id || $case->portal_invitation_status !== 'pending') {
                $this->invalid();
            }
            $case->forceFill([
                'family_assessment_user_id' => $user->id,
                'portal_invitation_status' => 'accepted',
                'portal_invitation_approved_by' => $approvedBy,
                'portal_invitation_approved_at' => now(),
                'portal_invitation_accepted_at' => now(),
                'portal_invitation_token' => null,
                'portal_invitation_expires_at' => null,
            ])->save();
        }
    }

    public function ownsAssessment(Lead $case): bool
    {
        $assessment = $case->assessment;
        $intake = $assessment?->intakeable;
        if (! $intake || ! AssessmentFormSchema::typeForClass($intake::class)
            || AssessmentCaseLink::hasApplicantConflict($intake, $case)) {
            return false;
        }
        return ! Lead::withTrashed()->whereKeyNot($case->id)
            ->whereIn('assessment_id', Assessment::where('intakeable_type', $assessment->intakeable_type)
                ->where('intakeable_id', $assessment->intakeable_id)->select('id'))
            ->exists();
    }

    private function matchesEmail(Lead $case, User $user): bool
    {
        return $case->email && Str::lower(trim($case->email)) === Str::lower(trim($user->email));
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['error' => 'Could not link the selected family cases. Confirm they share this email and have pending portal access requests.']);
    }
}
