<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AffiliatePortalSetup;
use App\Models\ActivityLog;
use App\Models\AffiliateApplication;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AffiliateCompanyController extends Controller
{
    public function update(Request $request, AffiliateApplication $application)
    {
        $data = $request->validate($this->contactRules() + [
            'phone' => 'required|string|max:60',
            'location' => 'required|string|max:255',
        ]);
        $data['email'] = $this->email($data['email']);
        $this->withCompany($application, function (AffiliateApplication $company, ?User $partner) use ($data) {
            $emailChanged = $company->email !== $data['email'];
            $this->ensureEmailAvailable($data['email'], $company, $partner);
            if ($emailChanged) {
                $company->forceFill(['uuid' => (string) Str::uuid(), 'verified_at' => null, 'draft_version' => $company->draft_version + 1]);
                if ($partner) {
                    $this->clearLogin($partner);
                }
            }
            $company->fill($data + ['company' => $data['name']])->save();
            $partner?->fill($data)->save();
            $this->record($company, 'updated');
        });

        return back()->with('success', 'Company details saved.');
    }

    public function storeRepresentative(Request $request, AffiliateApplication $application)
    {
        $data = $request->validate($this->contactRules());
        $data['email'] = $this->email($data['email']);
        $this->withCompany($application, function (AffiliateApplication $company, ?User $partner) use ($data) {
            abort_unless($partner && $company->decision === 'approved', 422, 'Approve the company before adding representatives.');
            $this->ensureEmailAvailable($data['email']);
            $representative = new User($data + [
                'role' => User::ROLE_SUB_AGENT, 'parent_agent_id' => $partner->id, 'is_active' => false, 'password' => Str::random(64),
            ]);
            $representative->forceFill(['affiliate_company_representative' => true])->save();
            $this->record($company, 'representative_added', $representative);
        });

        return back()->with('success', 'Representative added. Send a portal invitation when ready.');
    }

    public function updateRepresentative(Request $request, AffiliateApplication $application, int $representative)
    {
        $data = $request->validate($this->contactRules());
        $data['email'] = $this->email($data['email']);
        $this->withCompany($application, function (AffiliateApplication $company, ?User $partner) use ($representative, $data) {
            $user = $this->lockRepresentative($partner, $representative);
            if ($data['email'] !== $user->email) {
                $this->ensureEmailAvailable($data['email'], user: $user);
                $this->clearLogin($user);
                $user->is_active = false;
            }
            $user->fill($data)->save();
            $this->record($company, 'representative_updated', $user);
        });

        return back()->with('success', 'Representative details saved.');
    }

    public function inviteRepresentative(AffiliateApplication $application, int $representative)
    {
        try {
            $this->withCompany($application, function (AffiliateApplication $company, ?User $partner) use ($representative) {
                abort_unless($partner?->is_active && $company->decision === 'approved', 422, 'Approve company portal access before inviting representatives.');
                $user = $this->lockRepresentative($partner, $representative);
                $user->update(['is_active' => true]);
                $status = Password::sendResetLink(['email' => $user->email], function (User $recipient, string $token) use ($user) {
                    abort_unless($recipient->is($user), 409);
                    Mail::to($recipient->email)->send(new AffiliatePortalSetup($recipient->email,
                        route('password.reset', ['token' => $token, 'email' => $recipient->email])));
                });
                if ($status !== Password::RESET_LINK_SENT) {
                    throw ValidationException::withMessages(['representative' => 'The invitation could not be sent. Wait a minute and try again.']);
                }
                $this->record($company, 'representative_invited', $user);
            });
        } catch (TransportExceptionInterface) {
            throw ValidationException::withMessages(['representative' => 'The invitation email could not be delivered to the mail provider. Please try again.']);
        }

        return back()->with('success', 'Representative invitation sent.');
    }

    public function removeRepresentative(AffiliateApplication $application, int $representative)
    {
        $this->withCompany($application, function (AffiliateApplication $company, ?User $partner) use ($representative) {
            $user = $this->lockRepresentative($partner, $representative);
            $this->clearLogin($user);
            $user->update(['is_active' => false]);
            $user->delete();
            $this->record($company, 'representative_removed', $user);
        });

        return back()->with('success', 'Representative removed and access revoked.');
    }

    private function withCompany(AffiliateApplication $record, callable $action): void
    {
        try {
            DB::transaction(function () use ($record, $action) {
                $partner = $record->user_id ? User::withTrashed()->lockForUpdate()->findOrFail($record->user_id) : null;
                $company = AffiliateApplication::query()->lockForUpdate()->findOrFail($record->id);
                abort_unless($company->applicant_type === 'company' && ! $company->archived_at
                    && $company->user_id === $partner?->id && (! $partner || ($partner->role === User::ROLE_AGENT && ! $partner->trashed())), 404);
                $action($company, $partner);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'An application or account already uses this email. Review the existing record first.']);
        }
    }

    private function lockRepresentative(?User $partner, int $id): User
    {
        abort_unless($partner, 404);

        return User::query()->where('role', User::ROLE_SUB_AGENT)->where('affiliate_company_representative', true)
            ->where('parent_agent_id', $partner->id)->lockForUpdate()->findOrFail($id);
    }

    private function clearLogin(User $user): void
    {
        Password::deleteToken($user);
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
        }
        $user->forceFill(['password' => Str::random(64), 'remember_token' => Str::random(60), 'email_verified_at' => null,
            'affiliate_credentials_issued_at' => null]);
    }

    private function ensureEmailAvailable(string $email, ?AffiliateApplication $company = null, ?User $user = null): void
    {
        $usedByApplication = AffiliateApplication::whereRaw('LOWER(TRIM(email)) = ?', [$email])->when($company, fn ($query) => $query->whereKeyNot($company->id))->exists();
        $usedByAccount = User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->when($user, fn ($query) => $query->whereKeyNot($user->id))->exists();
        if ($usedByApplication || $usedByAccount) {
            throw ValidationException::withMessages(['email' => 'An application or account already uses this email. Review the existing record first.']);
        }
    }

    private function contactRules(): array
    {
        return ['name' => 'required|string|max:255', 'email' => 'required|email|max:255'];
    }

    private function email(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function record(AffiliateApplication $company, string $action, ?User $representative = null): void
    {
        ActivityLog::record('affiliate.company.'.$action, [
            'entity_type' => AffiliateApplication::class, 'entity_id' => $company->id,
            'properties' => ['representative_id' => $representative?->id],
        ]);
    }
}
