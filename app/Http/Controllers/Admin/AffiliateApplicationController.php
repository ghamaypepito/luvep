<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\User;
use App\Services\AffiliateOnboarding;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
                ->orderByRaw('CASE WHEN (verified_at IS NOT NULL OR (registered_by IS NOT NULL AND verification_deferred_at IS NOT NULL)) AND submitted_at IS NOT NULL AND decision IS NULL THEN 0 ELSE 1 END')
                ->latest('id')->paginate(25)->withQueryString()->through(function (AffiliateApplication $application) use ($onboarding) {
                    $partner = $application->user;
                    $state = $partner?->role === 'agent' ? $onboarding->accountState($partner, $application) : null;

                    return $application->only(['id', 'name', 'email', 'location', 'applicant_type']) + [
                        'status' => $this->status($application, $state),
                        'submitted_at' => $application->submitted_at?->toIso8601String(),
                        'detail_url' => route('admin.agents.applications.show', $application),
                        'archive_url' => ! $application->user_id && ! $application->archived_at
                            ? route('admin.agents.applications.archive', $application) : null,
                        'delete_url' => $application->canDelete() ? route('admin.agents.applications.destroy', $application) : null,
                        'account_state' => $state,
                        'account_actions' => array_values(array_intersect($onboarding->accountActions($state ?? ''), ['disable', 'archive'])),
                        'lifecycle_url' => $state ? route('admin.agents.lifecycle', $partner) : null,
                    ];
                }),
        ]);
    }

    public function create()
    {
        return inertia('admin/agents/RegisterApplication');
    }

    public function store(Request $request, AffiliateOnboarding $onboarding)
    {
        $data = $request->validate([
            'applicant_type' => 'required|in:individual,company', 'name' => 'required|string|max:255',
            'email' => 'required|email|max:255', 'phone' => 'required|string|max:60', 'location' => 'required|string|max:255',
            'company' => 'nullable|string|max:255', 'verification' => 'required|in:send,defer',
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));
        if ($data['applicant_type'] === 'company') {
            $data['company'] = $data['name'];
        }
        $duplicate = fn () => ValidationException::withMessages(['email' => 'An application or account already uses this email. Review the existing record first.']);
        if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists()
            || AffiliateApplication::whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists()) {
            throw $duplicate();
        }
        try {
            $application = DB::transaction(function () use ($data, $request) {
                $application = new AffiliateApplication(\Illuminate\Support\Arr::except($data, 'verification')
                    + ['uuid' => (string) Str::uuid(), 'submitted_at' => now()]);
                $application->forceFill([
                    'registered_by' => $request->user()->id,
                    'verification_deferred_at' => $data['verification'] === 'defer' ? now() : null,
                ])->save();
                ActivityLog::record('affiliate.application.staff_registered', [
                    'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
                    'properties' => ['verification' => $data['verification']],
                ]);

                return $application;
            });
        } catch (UniqueConstraintViolationException) {
            throw $duplicate();
        }
        $verifyNow = $data['verification'] === 'send';
        if ($verifyNow) {
            $onboarding->sendStatus($application);
        }

        return to_route('admin.agents.applications.show', $application)->with('success', $verifyNow
            ? 'Registration saved. Verification email requested.' : 'Registration saved. Email verification deferred.');
    }

    public function sendVerification(AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        abort_if($application->archived_at || $application->verified_at || $application->decision === 'declined'
            || $application->user()->onlyTrashed()->exists(), 422);
        $onboarding->sendStatus($application);
        ActivityLog::record('affiliate.application.verification_requested', [
            'entity_type' => AffiliateApplication::class, 'entity_id' => $application->id,
        ]);

        return back()->with('success', 'Verification email requested.');
    }

    public function show(AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $reviewable = $application->canReview();
        $partner = $application->user()->withTrashed()->first();
        $state = $partner?->role === 'agent' ? $onboarding->accountState($partner, $application) : null;

        return inertia('admin/agents/Application', [
            'application' => $application->only(['name', 'email', 'phone', 'location', 'company', 'applicant_type', 'created_at', 'submitted_at', 'verified_at', 'reviewed_at', 'activated_at', 'representative_name', 'representative_email', 'representative_phone']) + [
                'status' => $this->status($application, $state), 'reviewer' => \App\Models\User::withTrashed()->whereKey($application->reviewed_by)->value('name'),
                'partner_url' => $partner?->role === 'agent' ? route('admin.agents.show', $partner) : null,
                'agreement_version' => $application->agreement?->version,
                'approve_url' => $reviewable ? route('admin.agents.applications.approve', $application) : null,
                'decline_url' => $reviewable ? route('admin.agents.applications.decline', $application) : null,
                'verification_url' => ! $application->archived_at && ! $application->verified_at && ! $partner?->trashed() && $application->decision !== 'declined'
                    ? route('admin.agents.applications.send-verification', $application) : null,
                'verification_deferred' => $application->verification_deferred_at !== null,
                'representative_url' => $application->applicant_type === 'company' && ! $application->archived_at && ! $partner?->trashed()
                    ? route('admin.agents.applications.representative', $application) : null,
            ],
            'companyManagement' => self::companyManagement($application, $partner),
        ]);
    }

    public static function companyManagement(?AffiliateApplication $application, ?User $partner): ?array
    {
        if ($application?->applicant_type !== 'company' || $application->archived_at || $partner?->trashed()) {
            return null;
        }
        $reference = ['application' => $application->id];
        $representatives = $partner ? User::query()->where('parent_agent_id', $partner->id)
            ->where('role', User::ROLE_SUB_AGENT)->where('affiliate_company_representative', true)->orderBy('name')->get() : collect();

        return [
            'application' => $application->only(['name', 'email', 'phone', 'location']),
            'update_url' => route('admin.agents.company.update', $reference),
            'representative_url' => $partner ? route('admin.agents.company.representatives.store', $reference) : null,
            'can_invite' => (bool) $partner?->is_active,
            'representatives' => $representatives->map(function (User $user) use ($reference) {
                $params = $reference + ['representative' => $user->id];

                return $user->only(['id', 'name', 'email']) + [
                    'status' => ! $user->is_active ? 'Invitation needed' : ($user->email_verified_at ? 'Access granted' : 'Invited'),
                    'update_url' => route('admin.agents.company.representatives.update', $params),
                    'invite_url' => route('admin.agents.company.representatives.invite', $params),
                    'remove_url' => route('admin.agents.company.representatives.remove', $params),
                ];
            }),
        ];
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

    public function destroy(AffiliateApplication $application)
    {
        DB::transaction(function () use ($application) {
            $record = AffiliateApplication::query()->lockForUpdate()->findOrFail($application->id);
            if (! $record->canDelete()) {
                throw ValidationException::withMessages(['application' => 'This application has linked records and cannot be deleted.']);
            }

            ActivityLog::record('affiliate.application.deleted', [
                'entity_type' => AffiliateApplication::class, 'entity_id' => $record->id,
            ]);
            $record->delete();
        });

        return back()->with('success', 'Affiliate application deleted.');
    }

    public function decline(Request $request, AffiliateApplication $application, AffiliateOnboarding $onboarding)
    {
        $onboarding->review($application, $request->user(), false);

        return to_route('admin.agents.applications.show', $application)->with('success', 'Application declined.');
    }
}
