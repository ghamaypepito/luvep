<?php

namespace App\Services\Immigration;

use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\Lead;
use App\Models\User;
use App\Support\AssessmentFormSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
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

    public function review(Lead $primary): array
    {
        $email = $this->email($primary->email);
        $matching = Lead::immigrationCase()->whereKeyNot($primary->id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->with(['portalUser:id,lead_id,role', 'familyAssessmentUser:id,email,role,is_active'])
            ->orderBy('id')->get();
        $candidates = $matching
            ->filter(fn (Lead $case) => $this->canJoin($case, $case->portalUser, $case->familyAssessmentUser))
            ->map(fn (Lead $case) => [
                'id' => $case->id,
                'lead_id' => $case->lead_id,
                'name' => trim("{$case->first_name} {$case->last_name}"),
            ])->values();
        $approved = $primary->portal_invitation_status === 'accepted' && $primary->portalUser
            ? $this->sharedCases($primary->portalUser, $primary)->keyBy('id')
            : new Collection;

        $collision = in_array($primary->portal_invitation_status, ['pending', 'revoked'], true)
            ? $this->emailCollision($primary) : null;
        $formerCase = $collision?->lead;
        $canRecover = $collision && $this->canRelease($collision, $formerCase, $email);

        return [
            'email' => $email,
            'candidates' => $candidates,
            'matching_cases' => $matching->map(fn (Lead $case) => [
                'id' => $case->id,
                'lead_id' => $case->lead_id,
                'name' => trim("{$case->first_name} {$case->last_name}"),
                'approved' => $approved->has($case->id),
                'assessment_available' => $approved->has($case->id) && $this->assessmentAvailable($approved->get($case->id)),
            ])->values(),
            'recovery' => $canRecover ? [
                'case_id' => $formerCase->id,
                'reference' => $formerCase->lead_id,
                'name' => trim("{$formerCase->first_name} {$formerCase->last_name}"),
            ] : null,
            'blocked' => $collision !== null && ! $canRecover,
        ];
    }

    public function emailCollision(Lead $primary, bool $lock = false): ?User
    {
        return User::withTrashed()->where(fn ($query) => $query->whereNull('lead_id')->orWhere('lead_id', '!=', $primary->id))
            ->whereRaw('LOWER(TRIM(email)) = ?', [$this->email($primary->email)])
            ->orderByRaw('CASE WHEN role = ? THEN 1 ELSE 0 END', [User::ROLE_REVOKED_LEAD])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function releaseRevokedEmail(User $holder, Lead $primary, int $confirmedCaseId): void
    {
        $formerCase = Lead::whereKey($confirmedCaseId)->lockForUpdate()->first();
        if (! $this->canRelease($holder, $formerCase, $this->email($primary->email))) {
            throw ValidationException::withMessages(['error' => 'The former account changed. Reopen the invitation and verify the account before retrying.']);
        }

        // Retain the previous owner, user ID and case history on a non-routable login address.
        Password::deleteToken($holder);
        $holder->forceFill([
            'email' => 'revoked-'.Str::uuid().'@portal.invalid',
            'password' => Str::random(64),
            'remember_token' => null,
            'is_active' => false,
        ])->save();
        $this->removeDatabaseSessions($holder);

        ActivityLog::record('portal_invitation.revoked_email_released', [
            'description' => 'Released a revoked family portal login email for a different case.',
            'properties' => ['former_case_id' => $formerCase->id, 'former_user_id' => $holder->id, 'new_case_id' => $primary->id],
        ]);
    }

    public function removeDatabaseSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
        }
    }

    public function email(?string $value): string
    {
        return Str::lower(trim($value ?? ''));
    }

    private function canRelease(User $holder, ?Lead $formerCase, string $email): bool
    {
        return ! $holder->trashed() && $holder->role === User::ROLE_REVOKED_LEAD && $formerCase?->is_immigration_case
            && (int) $holder->lead_id === $formerCase->id
            && filter_var($this->email($formerCase->email), FILTER_VALIDATE_EMAIL)
            && $this->email($formerCase->email) !== $email
            && $this->email($holder->email) === $email
            && ! Lead::where('family_assessment_user_id', $holder->id)->exists();
    }

    private function canJoin(Lead $case, ?User $ownAccount, ?User $previousLogin): bool
    {
        if ($ownAccount && $ownAccount->role !== User::ROLE_REVOKED_LEAD) {
            return false;
        }
        if ($case->family_assessment_user_id) {
            return $case->portal_invitation_status === 'accepted'
                && ($previousLogin?->role !== User::ROLE_LEAD || ! $previousLogin->is_active
                    || ! $this->matchesEmail($case, $previousLogin));
        }

        return in_array($case->portal_invitation_status, [null, 'none', 'pending', 'revoked'], true);
    }

    /** Grant only explicitly selected cases while the primary case is locked. */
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
            if (! $this->matchesEmail($case, $user)) {
                $this->invalid();
            }
            if ((int) $case->family_assessment_user_id === $user->id && $case->portal_invitation_status === 'accepted') {
                continue;
            }
            $formerLogin = $case->family_assessment_user_id ? $case->familyAssessmentUser()->lockForUpdate()->first() : null;
            if (! $this->canJoin($case, $case->portalUser()->lockForUpdate()->first(), $formerLogin)) {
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
            ActivityLog::record('portal_invitation.family_assessment_approved', [
                'description' => 'Approved a case for a shared family portal login.',
                'properties' => ['primary_case_id' => $primary->id, 'family_case_id' => $case->id, 'former_user_id' => $formerLogin?->id],
            ]);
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

    public function assessmentAvailable(Lead $case): bool
    {
        if ($case->assessment_id) {
            return $this->ownsAssessment($case);
        }

        $visa = app(CaseChecklistService::class)->resolveVisaType($case);

        return (bool) ($visa && CaseAssessmentDraft::intakeClass($visa, $case->inz_visa_type));
    }

    private function matchesEmail(Lead $case, User $user): bool
    {
        return $this->email($case->email) !== '' && $this->email($case->email) === $this->email($user->email);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['error' => 'Could not link the selected family cases. Review the current email addresses and access status before retrying.']);
    }
}
