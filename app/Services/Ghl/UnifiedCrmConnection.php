<?php

namespace App\Services\Ghl;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

class UnifiedCrmConnection
{
    public function __construct(private GhlConnection $marketing) {}

    public function token(): string
    {
        return $this->credential('messages_token') ?: $this->marketing->token();
    }

    public function staffToken(): string
    {
        return $this->credential('staff_token') ?: (string) config('services.ghl.staff_token');
    }

    public function companyId(): string
    {
        return $this->setting('company_id', 'staff_company_id');
    }

    public function sender(?User $user = null): string
    {
        $workspace = $this->setting('sender', 'crm_email_from');
        $staff = $user?->highlevel_sender_email;

        if ($user && $this->personalOnly()) {
            return \App\Support\UnifiedCrmAccess::staff($user) && $staff && $this->isStaffSender($staff, $workspace)
                ? $staff : '';
        }

        return $staff && $this->isStaffSender($staff, $workspace) ? $staff : $workspace;
    }

    public static function personalOnly(): bool
    {
        return \App\Support\UnifiedCrmAccess::enabled() && (bool) Setting::get('unified_crm_ghl.personal_only', false);
    }

    public function assignStaffSender(User $user): void
    {
        if (! \App\Support\UnifiedCrmAccess::enabled() || $user->highlevel_sender_email) {
            return;
        }

        $workspace = $this->sender();
        $domain = strtolower(substr(strrchr($workspace, '@') ?: '', 1));
        $localPart = strtolower(strstr($user->email, '@', true) ?: '');
        $localPart = trim(substr(preg_replace('/[^a-z0-9]+/', '.', $localPart), 0, 45), '.');
        $candidate = ($localPart ?: 'staff-'.$user->id).'@'.$domain;

        if (strcasecmp($candidate, $workspace) === 0) {
            $candidate = 'staff-'.$user->id.'@'.$domain;
        }
        if (! $this->isStaffSender($candidate, $workspace)) {
            return;
        }

        if (User::withTrashed()->where('highlevel_sender_email', $candidate)->exists()) {
            $candidate = ($localPart ?: 'staff').'.staff-'.$user->id.'@'.$domain;
        }

        try {
            $user->forceFill(['highlevel_sender_email' => $candidate])->saveQuietly();
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // A concurrent onboarding may have claimed the same login prefix.
            if (! User::withTrashed()->where('highlevel_sender_email', $candidate)->exists()) {
                throw $e;
            }
            $user->forceFill(['highlevel_sender_email' => 'luvep-staff-'.$user->id.'@'.$domain])->saveQuietly();
        }
    }

    private function isStaffSender(string $staff, string $workspace): bool
    {
        return filter_var($staff, FILTER_VALIDATE_EMAIL) !== false
            && str_ends_with(strtolower($staff), '@mail.luvep.com')
            && str_ends_with(strtolower($workspace), '@mail.luvep.com')
            && strcasecmp($staff, $workspace) !== 0;
    }

    public function recipient(): string
    {
        return $this->setting('recipient', 'crm_test_recipient');
    }

    public function allowsRecipient(?string $email): bool
    {
        $email = trim((string) $email);
        $test = $this->recipient();

        return $test !== '' ? strcasecmp($email, $test) === 0
            : app()->environment('production') && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function credential(string $key): string
    {
        if (! \App\Support\UnifiedCrmAccess::enabled()) {
            return '';
        }

        $value = Setting::get('unified_crm_ghl.'.$key);
        try {
            return $value ? Crypt::decryptString($value) : '';
        } catch (DecryptException) {
            return '';
        }
    }

    private function setting(string $key, string $configuration): string
    {
        return \App\Support\UnifiedCrmAccess::enabled()
            ? (string) Setting::get('unified_crm_ghl.'.$key, config('services.ghl.'.$configuration))
            : '';
    }

    public function linkedStaffId(User $user): ?string
    {
        $link = Setting::get('unified_crm_ghl.staff_identity.'.$user->id, []);
        if ($user->highlevel_user_id) {
            return $user->highlevel_user_id;
        }

        return ($link['email'] ?? null) === mb_strtolower(trim($user->email)) ? ($link['id'] ?? null) : null;
    }

    public function linkExistingStaff(User $user): string
    {
        $email = mb_strtolower(trim($user->email));
        $id = $this->linkedStaffId($user);
        $members = $this->matchingStaff($user, $id);
        if ($members === null) {
            return 'unverified';
        }
        if ($members === []) {
            return 'no_match';
        }
        if (count($members) !== 1) {
            return 'ambiguous';
        }
        if (! $user->highlevel_user_id) {
            // A personal identity link does not enroll the user in Luvep-managed provisioning.
            Setting::set('unified_crm_ghl.staff_identity.'.$user->id, [
                'email' => $email, 'id' => $members[0]['id'],
            ], 'json');
        }
        return 'verified';
    }

    public function checkStaffMembership(User $user): string
    {
        $id = $this->linkedStaffId($user);
        if (! $id) {
            return 'not_linked';
        }
        $members = $this->matchingStaff($user, $id);

        return match ($members === null ? null : count($members)) {
            0 => 'no_access',
            1 => 'verified',
            default => 'unverified',
        };
    }

    public function socialReplyAccess(User $user): array
    {
        if (! $id = $this->linkedStaffId($user)) {
            return ['status' => 'not_linked'];
        }

        $members = $this->matchingStaff($user, $id);
        if ($members === null || count($members) > 1) {
            return ['status' => 'unverified'];
        }
        if ($members === []) {
            return ['status' => 'no_access'];
        }
        $permissions = $members[0]['permissions'] ?? [];
        if (($permissions['conversationsEnabled'] ?? null) !== true) {
            return ['status' => 'conversations_disabled'];
        }

        return ['status' => 'verified', 'staffId' => $id, 'assignedOnly' => ! empty($permissions['assignedDataOnly'])];
    }

    private function matchingStaff(User $user, ?string $id): ?array
    {
        if (! $this->staffToken() || ! $this->companyId() || ! $user->email) {
            return null;
        }

        try {
            $members = Http::baseUrl('https://services.leadconnectorhq.com')->withToken($this->staffToken())
                ->acceptJson()->withHeaders(['Version' => 'v3'])->withoutRedirecting()
                ->connectTimeout(3)->timeout(8)->get('/users/search', [
                    'locationId' => GhlConnection::LOCATION, 'companyId' => $this->companyId(),
                    ...($id ? ['ids' => $id] : ['query' => trim($user->email)]),
                ])->throw()->json('users');
            if (! is_array($members)) {
                return null;
            }

            return array_values(array_filter($members, fn ($member) =>
                is_array($member) && is_string($member['id'] ?? null) && $member['id'] !== ''
                && (! $id || $member['id'] === $id)
                && empty($member['deleted'])
                && ($member['isActive'] ?? true) !== false
                && strcasecmp(trim($member['email'] ?? ''), trim($user->email)) === 0
                && in_array(GhlConnection::LOCATION, $member['roles']['locationIds'] ?? [], true)
            ));
        } catch (\Throwable) {
            return null;
        }
    }

    public function verify(string $kind): int
    {
        $staff = $kind === 'staff';
        $token = $staff ? $this->staffToken() : $this->token();
        if (! $token || ($staff && ! $this->companyId())) {
            return 422;
        }

        $response = Http::baseUrl('https://services.leadconnectorhq.com')->withToken($token)
            ->acceptJson()->withHeaders(['Version' => 'v3'])->withoutRedirecting()
            ->connectTimeout(3)->timeout(8)->get($staff ? '/users/search' : '/conversations/search', [
                'locationId' => GhlConnection::LOCATION, 'limit' => 1,
                ...($staff ? ['companyId' => $this->companyId()] : []),
            ]);

        return $response->successful() && is_array($response->json($staff ? 'users' : 'conversations'))
            ? 200 : ($response->successful() ? 502 : $response->status());
    }
}
