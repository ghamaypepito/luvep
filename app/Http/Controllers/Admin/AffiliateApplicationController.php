<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateApplication;
use App\Services\AffiliateOnboarding;
use Illuminate\Http\Request;

class AffiliateApplicationController extends Controller
{
    public function index(Request $request, AffiliateOnboarding $onboarding)
    {
        $search = trim($request->validate(['search' => 'nullable|string|max:255'])['search'] ?? '');
        $archived = $request->boolean('archived');
        $archivedPartner = fn ($partner) => $partner->onlyTrashed();

        return inertia('admin/agents/Applications', [
            'search' => $search,
            'archived' => $archived,
            'applications' => AffiliateApplication::with(['user' => fn ($partner) => $partner->withTrashed()])
                ->when($archived, fn ($query) => $query->where(fn ($rows) => $rows
                    ->whereNotNull('archived_at')->orWhereHas('user', $archivedPartner)),
                    fn ($query) => $query->whereNull('archived_at')->whereDoesntHave('user', $archivedPartner))
                ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                    ->where('email', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%')))
                ->orderByRaw('CASE WHEN verified_at IS NOT NULL AND submitted_at IS NOT NULL AND decision IS NULL THEN 0 ELSE 1 END')
                ->latest('id')->paginate(25)->withQueryString()->through(function (AffiliateApplication $application) use ($onboarding) {
                    $partner = $application->user;
                    $state = $partner?->role === 'agent' ? $onboarding->accountState($partner, $application) : null;

                    return $application->only(['id', 'name', 'email', 'location', 'applicant_type']) + [
                        'status' => $this->status($application, $state),
                        'submitted_at' => $application->submitted_at?->toIso8601String(),
                        'detail_url' => route('admin.agents.applications.show', $application),
                        'archive_url' => ! $application->user_id && ! $application->archived_at
                            ? route('admin.agents.applications.archive', $application) : null,
                        'account_state' => $state,
                        'account_actions' => array_values(array_intersect($onboarding->accountActions($state ?? ''), ['disable', 'archive'])),
                        'lifecycle_url' => $state ? route('admin.agents.lifecycle', $partner) : null,
                    ];
                }),
        ]);
    }

    public function show(AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $reviewable = ! $application->archived_at && $application->verified_at && $application->submitted_at && ! $application->decision;
        $partner = $application->user()->withTrashed()->first();
        $state = $partner?->role === 'agent' ? $onboarding->accountState($partner, $application) : null;

        return inertia('admin/agents/Application', [
            'application' => $application->only(['name', 'email', 'phone', 'location', 'company', 'applicant_type', 'created_at', 'submitted_at', 'verified_at', 'reviewed_at', 'activated_at', 'representative_name', 'representative_email', 'representative_phone']) + [
                'status' => $this->status($application, $state), 'reviewer' => \App\Models\User::withTrashed()->whereKey($application->reviewed_by)->value('name'),
                'partner_url' => $partner?->role === 'agent' ? route('admin.agents.show', $partner) : null,
                'agreement_version' => $application->agreement?->version,
                'approve_url' => $reviewable ? route('admin.agents.applications.approve', $application) : null,
                'decline_url' => $reviewable ? route('admin.agents.applications.decline', $application) : null,
                'representative_url' => $application->applicant_type === 'company' && ! $application->archived_at && ! $partner?->trashed()
                    ? route('admin.agents.applications.representative', $application) : null,
            ],
        ]);
    }

    public function representative(Request $request, AffiliateApplication $application)
    {
        abort_unless($application->applicant_type === 'company' && ! $application->archived_at
            && ! $application->user()->withTrashed()->first()?->trashed(), 422);
        $data = $request->validate([
            'representative_name' => 'required|string|max:255',
            'representative_email' => 'nullable|required_without:representative_phone|email|max:255',
            'representative_phone' => 'nullable|required_without:representative_email|string|max:60',
        ]);
        $application->forceFill($data)->saveOrFail();

        return back()->with('success', 'Company representative updated.');
    }

    private function status(AffiliateApplication $application, ?string $accountState): string
    {
        return match ($accountState) {
            'archived' => 'Archived',
            'disabled' => 'Disabled',
            default => $application->status(),
        };
    }

    public function archive(Request $request, AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $onboarding->archiveApplication($application, $request->user());

        return back()->with('success', 'Affiliate application archived.');
    }

    public function approve(Request $request, AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $onboarding->review($application, $request->user(), true);

        return to_route('admin.agents.show', $application->fresh()->user_id)->with('success', 'Application approved. Prepare and send the affiliate agreement.');
    }

    public function decline(Request $request, AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $onboarding->review($application, $request->user(), false);

        return to_route('admin.agents.applications.show', $application)->with('success', 'Application declined.');
    }
}
