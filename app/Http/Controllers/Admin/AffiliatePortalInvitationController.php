<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AffiliatePortalSetup;
use App\Mail\AffiliatePortalCredentials;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\User;
use App\Services\PortalPassphrase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AffiliatePortalInvitationController extends Controller
{
    public function index()
    {
        $invitations = AffiliateApplication::query()
            ->whereNotNull('portal_access_requested_at')
            ->with(['user.companyRepresentatives', 'portalAccessRequester:id,name', 'portalAccessApprover:id,name'])
            ->orderByDesc('portal_access_requested_at')
            ->paginate(25)
            ->through(function (AffiliateApplication $application) {
                $partner = $application->user;
                $active = $application->matchesPartner($partner) && $partner->is_active;
                $canIssue = $active && ! $application->archived_at && $application->activated_at && $application->portal_access_approved_by;
                $status = match (true) {
                    ! $application->matchesPartner($partner) => 'Unavailable',
                    $active => $partner->last_login_at ? 'Active' : 'Invitation sent',
                    $application->activated_at !== null => 'Disabled',
                    $application->agreement_signed_at !== null => 'Pending approval',
                    default => 'Awaiting signatures',
                };

                return [
                    'id' => $application->id,
                    'name' => $application->name,
                    'email' => $application->email,
                    'status' => $status,
                    'requested_by' => $application->portalAccessRequester?->name,
                    'requested_at' => $application->portal_access_requested_at->toIso8601String(),
                    'approved_by' => $application->portalAccessApprover?->name,
                    'approved_at' => $application->activated_at?->toIso8601String(),
                    'sent_at' => $application->portal_access_sent_at?->toIso8601String(),
                    'early_access_reason' => $application->portal_access_early_reason,
                    'agreement_pending' => $application->hasEarlyPortalAccess() && ! $application->agreement_signed_at,
                    'early_access_url' => $status === 'Awaiting signatures'
                        ? route('admin.portal-invitations.affiliates.grant-early-access', $partner) : null,
                    'profile_url' => $partner?->role === 'agent' ? route('admin.agents.show', $partner) : null,
                    'approve_url' => $status === 'Pending approval' ? route('admin.portal-invitations.affiliates.approve', $partner) : null,
                    'resend_url' => $active && $application->portal_access_approved_by
                        ? route('admin.portal-invitations.affiliates.resend', $partner) : null,
                    'sign_in_url' => $active ? route('login') : null,
                    'credential_recipients' => $canIssue
                        ? collect([$partner])->concat($application->applicant_type === 'company' ? $partner->companyRepresentatives : [])
                            ->map(fn (User $recipient) => [
                                'name' => $recipient->name, 'email' => $recipient->email,
                                'requires_confirmation' => $this->requiresResetConfirmation($recipient),
                                'active' => $recipient->is_active,
                                'url' => route('admin.portal-invitations.affiliates.credentials', [
                                    'agent' => $partner, 'representative' => $recipient->is($partner) ? null : $recipient->id,
                                ]),
                            ])->values()
                        : [],
                ];
            });

        return inertia('admin/AffiliatePortalInvitations', compact('invitations'));
    }

    public function requestAccess(Request $request, User $agent)
    {
        DB::transaction(function () use ($request, $agent) {
            [$partner, $application] = $this->lockApplication($agent);
            abort_if($partner->is_active || $application->activated_at, 422, 'This account has already completed onboarding.');
            if ($application->portal_access_requested_at) {
                return;
            }

            $application->update(['portal_access_requested_at' => now(), 'portal_access_requested_by' => $request->user()->id]);
            ActivityLog::record('affiliate.portal_access.requested', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
            ]);
        });

        return back()->with('success', 'Portal access requested. An admin can review it in Portal Invitations.');
    }

    public function approve(Request $request, User $agent)
    {
        DB::transaction(function () use ($request, $agent) {
            [$partner, $application] = $this->lockApplication($agent);
            $agreement = $application->agreement;
            if (! $application->portal_access_requested_at || ! $application->agreement_signed_at
                || $application->activated_at || $partner->is_active
                || ! $agreement || $agreement->agent_id !== $partner->id || $agreement->is_draft || ! $agreement->isCurrent()
                || ! $agreement->isSignedByAgent() || ! $agreement->isSignedByCompany()) {
                throw ValidationException::withMessages(['error' => 'Approval requires a pending request and both signatures on the current agreement.']);
            }

            $this->activateAndSendSetup($partner, $application, $request->user());
            ActivityLog::record('affiliate.application.activated', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
                'properties' => ['partner_id' => $partner->id, 'agreement_id' => $agreement->id],
            ]);
        });

        return back()->with('success', 'Affiliate portal access approved. The password setup email was sent.');
    }

    public function grantEarlyAccess(Request $request, User $agent)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $reason = $request->validate(['reason' => 'required|string|max:1000'])['reason'];

        DB::transaction(function () use ($request, $agent, $reason) {
            [$partner, $application] = $this->lockApplication($agent);
            if (! $application->portal_access_requested_at || $application->agreement_signed_at
                || $application->activated_at || $partner->is_active) {
                throw ValidationException::withMessages(['error' => 'Early access requires a pending request and an unsigned agreement or no agreement.']);
            }

            $this->activateAndSendSetup($partner, $application, $request->user(), $reason);
            ActivityLog::record('affiliate.portal_access.early_granted', [
                'entity_type' => AffiliateApplication::class,
                'entity_id' => $application->id,
                'properties' => ['partner_id' => $partner->id, 'reason' => $reason],
            ]);
        });

        return back()->with('success', 'Early access granted. The password setup email was sent.');
    }

    private function activateAndSendSetup(User $partner, AffiliateApplication $application, User $approver, ?string $reason = null): void
    {
        $partner->update(['is_active' => true]);
        $application->update([
            'activated_at' => now(),
            'portal_access_approved_by' => $approver->id,
            'portal_access_early_reason' => $reason,
        ]);
        $this->sendSetup($partner, $application);
    }

    public function resend(User $agent)
    {
        DB::transaction(function () use ($agent) {
            [$partner, $application] = $this->lockApplication($agent);
            abort_unless($application->portal_access_approved_by && $application->activated_at && $partner->is_active, 422,
                'Only approved, active accounts can receive a setup email.');
            $this->sendSetup($partner, $application);
            ActivityLog::record('affiliate.portal_access.resent', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
            ]);
        });

        return back()->with('success', 'A fresh password setup email was sent.');
    }

    public function generateCredentials(Request $request, User $agent, ?int $representative = null)
    {
        $request->validate(['confirm_reset' => 'sometimes|boolean']);

        $result = DB::transaction(function () use ($request, $agent, $representative) {
            [$partner, $application] = $this->lockApplication($agent);
            abort_unless(! $application->archived_at && $application->activated_at
                && $application->portal_access_approved_by && $partner->is_active, 422, 'Approve portal access before generating credentials.');

            $recipient = $partner;
            if ($representative !== null) {
                abort_unless($application->applicant_type === 'company', 404);
                $recipient = $partner->companyRepresentatives()->lockForUpdate()->findOrFail($representative);
            }
            if ($this->requiresResetConfirmation($recipient) && ! $request->boolean('confirm_reset')) {
                throw ValidationException::withMessages(['confirm_reset' => 'Confirm before issuing credentials for an existing login.']);
            }

            $password = app(PortalPassphrase::class)->generate();
            $recipient->forceFill([
                'is_active' => true,
                'password' => $password,
                'affiliate_credentials_issued_at' => now(),
                'remember_token' => null,
            ])->saveQuietly();
            Password::deleteToken($recipient);
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $recipient->id)->delete();
            }

            $instructions = implode("\n", [
                'Your EP Affiliate Partner Portal access has been approved.',
                'Sign in: '.route('login'),
                'Login email: '.$recipient->email,
                'Password: '.$password,
            ]);
            $mailSent = true;
            try {
                Mail::to($recipient->email)->cc(config('mail.affiliate_credentials_cc', 'eireen@dimmigration.co'))
                    ->send(new AffiliatePortalCredentials($instructions));
            } catch (TransportExceptionInterface) {
                $mailSent = false;
            }
            if ($mailSent && $recipient->is($partner)) {
                $application->update(['portal_access_sent_at' => now()]);
            }
            ActivityLog::record('affiliate.portal_access.credentials_issued', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
                'properties' => ['recipient_id' => $recipient->id, 'mail_sent' => $mailSent],
            ]);

            return ['instructions' => $instructions, 'mail_sent' => $mailSent];
        });

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    private function requiresResetConfirmation(User $recipient): bool
    {
        return (bool) ($recipient->last_login_at || $recipient->affiliate_credentials_issued_at
            || ($recipient->affiliate_company_representative && $recipient->email_verified_at));
    }

    private function lockApplication(User $agent): array
    {
        $partner = User::query()->where('role', 'agent')->lockForUpdate()->findOrFail($agent->id);
        $application = AffiliateApplication::where('user_id', $partner->id)->lockForUpdate()->first();
        abort_unless($application?->matchesPartner($partner) && $application->submitted_at, 404);

        return [$partner, $application];
    }

    private function sendSetup(User $partner, AffiliateApplication $application): void
    {
        try {
            $status = Password::sendResetLink(['email' => $application->email], function (User $recipient, string $token) use ($partner) {
                abort_unless($recipient->is($partner), 409);
                $url = route('password.reset', ['token' => $token, 'email' => $partner->email]);
                Mail::to($partner->email)->send(new AffiliatePortalSetup($partner->email, $url));
            });
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface) {
            throw ValidationException::withMessages(['error' => 'The setup email could not be sent. Check mail delivery and retry.']);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['error' => $status === Password::RESET_THROTTLED
                ? 'A setup link was requested recently. Wait a minute and retry.'
                : 'The setup email could not be sent. Check the verified email and retry.']);
        }
        $application->update(['portal_access_sent_at' => now()]);
    }
}
