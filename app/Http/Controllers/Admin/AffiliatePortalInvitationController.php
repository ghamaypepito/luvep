<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AffiliatePortalSetup;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AffiliatePortalInvitationController extends Controller
{
    public function index()
    {
        $invitations = AffiliateApplication::query()
            ->whereNotNull('portal_access_requested_at')
            ->with(['user', 'portalAccessRequester:id,name', 'portalAccessApprover:id,name'])
            ->orderByDesc('portal_access_requested_at')
            ->paginate(25)
            ->through(function (AffiliateApplication $application) {
                $partner = $application->user;
                $active = $application->matchesPartner($partner) && $partner->is_active;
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
                    'profile_url' => $partner?->role === 'agent' ? route('admin.agents.show', $partner) : null,
                    'approve_url' => $status === 'Pending approval' ? route('admin.portal-invitations.affiliates.approve', $partner) : null,
                    'resend_url' => $active && $application->portal_access_approved_by
                        ? route('admin.portal-invitations.affiliates.resend', $partner) : null,
                    'sign_in_url' => $active ? route('login') : null,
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

            $partner->update(['is_active' => true]);
            $application->update(['activated_at' => now(), 'portal_access_approved_by' => $request->user()->id]);
            $this->sendSetup($partner, $application);
            ActivityLog::record('affiliate.application.activated', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
                'properties' => ['partner_id' => $partner->id, 'agreement_id' => $agreement->id],
            ]);
        });

        return back()->with('success', 'Affiliate portal access approved. The password setup email was sent.');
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
