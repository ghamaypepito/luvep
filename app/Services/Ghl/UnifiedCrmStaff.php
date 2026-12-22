<?php

namespace App\Services\Ghl;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class UnifiedCrmStaff
{
    public function __construct(private UnifiedCrmConnection $connection) {}

    public function sync(User $user): void
    {
        if (! \App\Support\UnifiedCrmAccess::enabled() || ! ($user->highlevel_access || $user->highlevel_user_id)) {
            return;
        }

        try {
            Cache::lock('unified-crm-staff:'.$user->id, 75)->block(3, function () use ($user) {
                $user->refresh();
                $deleting = $user->highlevel_sync_status === 'deletion_pending';
                $desired = $user->highlevel_access && $user->is_active && ! $user->trashed()
                    && ! in_array($user->role, ['agent', 'sub_agent', 'lead', 'revoked_lead'], true);
                if ($deleting && $desired) {
                    return;
                }
                if (! $deleting) {
                    $user->forceFill(['highlevel_sync_status' => 'pending'])->saveQuietly();
                }
                $token = $this->connection->staffToken();
                $company = $this->connection->companyId();
                if (! $token || ! $company) {
                    $user->forceFill(['highlevel_sync_status' => $deleting ? 'deletion_pending' : 'needs_connection'])->saveQuietly();

                    return;
                }

                $http = $this->client($token);
                $remoteId = $user->highlevel_user_id;
                $location = GhlConnection::LOCATION;

                if (! $remoteId) {
                    $results = $http->get('/users/search', [
                        'companyId' => $company, 'locationId' => $location, 'query' => $user->email,
                    ])->throw()->json('users');
                    if (! is_array($results)) {
                        throw new RuntimeException('Invalid HighLevel staff search response.');
                    }
                    $matches = array_values(array_filter($results, fn ($item) =>
                        strcasecmp($item['email'] ?? '', $user->email) === 0));
                    if (count($matches) > 1) {
                        throw new RuntimeException('Multiple HighLevel staff accounts have this email.');
                    }
                    $alreadyInLocation = in_array($location, $matches[0]['roles']['locationIds'] ?? [], true);
                    // Existing users are managed only when they already belong to this location.
                    if ($matches && ! $alreadyInLocation) {
                        throw new RuntimeException('Existing HighLevel user must be assigned to this location first.');
                    }
                    $remoteId = $matches[0]['id'] ?? null;
                    if (! $remoteId && $desired) {
                        [$first, $last] = array_pad(preg_split('/\s+/', trim($user->name), 2), 2, '');
                        $remoteId = $http->post('/users/', [
                            'companyId' => $company, 'email' => $user->email,
                            'firstName' => $first, 'lastName' => $last,
                            'password' => Str::password(32),
                            'type' => 'account', 'role' => 'user', 'locationIds' => [$location],
                            'permissions' => ['contactsEnabled' => true, 'workflowsEnabled' => false,
                                'campaignsEnabled' => false, 'settingsEnabled' => false, 'tagsEnabled' => false,
                                'triggersEnabled' => false, 'funnelsEnabled' => false, 'websitesEnabled' => false,
                                'opportunitiesEnabled' => false, 'paymentsEnabled' => false, 'exportPaymentsEnabled' => false,
                                'membershipsEnabled' => false, 'communitiesEnabled' => false],
                        ])->throw()->json('id');
                        if (! is_string($remoteId) || $remoteId === '') {
                            throw new RuntimeException('HighLevel did not confirm the new staff identifier.');
                        }
                    }
                }
                if ($remoteId) {
                    if (! $desired) {
                        $members = $http->get('/users/search', [
                            'companyId' => $company, 'locationId' => $location, 'ids' => $remoteId,
                        ])->throw()->json('users');
                        if ($members === []) {
                            $user->forceFill(['highlevel_sync_status' => 'revoked'])->saveQuietly();

                            return;
                        }
                        if ($deleting) {
                            return;
                        }
                        if (! is_array($members) || ! in_array($remoteId, array_column($members, 'id'), true)) {
                            throw new RuntimeException('Could not verify location membership.');
                        }
                    }
                    $path = '/users/'.rawurlencode($remoteId);
                    $remote = $http->get($path)->throw()->json();
                    $locations = $remote['roles']['locationIds'] ?? null;
                    if (! $this->matchesStaff($remote, $user, $remoteId, $company)) {
                        throw new RuntimeException('HighLevel user is outside the managed staff scope.');
                    }
                    $user->forceFill(['highlevel_user_id' => $remoteId])->saveQuietly();
                    if (in_array($location, $locations, true) !== $desired) {
                        $next = $desired ? [...$locations, $location] : array_values(array_diff($locations, [$location]));
                        // HighLevel rejects an empty location list. Never silently delete a staff identity.
                        if ($next === []) {
                            $user->forceFill(['highlevel_sync_status' => 'removal_required'])->saveQuietly();

                            return;
                        }
                        $http->put($path, ['locationIds' => $next])->throw();
                        $confirmed = $http->get($path)->throw()->json('roles.locationIds');
                        if (! is_array($confirmed) || array_diff($confirmed, $next) || array_diff($next, $confirmed)) {
                            throw new RuntimeException('HighLevel did not confirm the requested location access.');
                        }
                    }
                }
                if ($desired) {
                    $this->connection->assignStaffSender($user);
                }
                $user->forceFill(['highlevel_sync_status' => $desired ? 'active' : 'revoked'])->saveQuietly();
            });
        } catch (Throwable $exception) {
            // Keep Luvep access changes applied. A retry re-reads HighLevel before any write.
            User::withTrashed()->whereKey($user->id)
                ->where('highlevel_sync_status', 'pending')->update(['highlevel_sync_status' => 'needs_review']);
        }
    }

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl('https://services.leadconnectorhq.com')->withToken($token)
            ->acceptJson()->withHeaders(['Version' => 'v3'])->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }

    private function matchesStaff(array $remote, User $user, string $id, string $company): bool
    {
        return ($remote['id'] ?? null) === $id && $id !== ''
            && strcasecmp($remote['email'] ?? '', $user->email) === 0
            && ($remote['roles']['type'] ?? null) === 'account'
            && ($remote['roles']['role'] ?? null) === 'user'
            && is_array($remote['roles']['locationIds'] ?? null)
            && ($remote['companyId'] ?? $company) === $company;
    }

    // Only called by the explicit confirmation action. Background sync never deletes a user.
    public function confirmDeletion(User $user, string $id, string $email): bool
    {
        if (! \App\Support\UnifiedCrmAccess::enabled()) {
            return false;
        }

        return Cache::lock('unified-crm-staff:'.$user->id, 75)->block(3, function () use ($user, $id, $email) {
            $user->refresh();
            $company = $this->connection->companyId();
            $token = $this->connection->staffToken();
            if (! $company || ! $token || $user->is_active || $user->trashed()
                || $user->highlevel_sync_status !== 'removal_required'
                || $user->highlevel_user_id !== $id || $user->email !== $email) {
                return false;
            }
            $http = $this->client($token);
            $path = '/users/'.rawurlencode($id);
            $remote = $http->get($path)->throw()->json();
            if (! $this->matchesStaff($remote, $user, $id, $company)
                || $remote['roles']['locationIds'] !== [GhlConnection::LOCATION]) {
                return false;
            }

            // Claim this confirmation only if no concurrent change re-enabled or remapped the user.
            $claimed = User::whereKey($user->id)->where('is_active', false)->where('email', $email)
                ->where('highlevel_user_id', $id)->where('highlevel_sync_status', 'removal_required')
                ->update(['highlevel_sync_status' => 'deletion_pending']);
            if (! $claimed) {
                return false;
            }
            // HighLevel queues deletion. Keep ambiguous responses pending until membership is checked.
            $result = $http->delete($path);
            if ($result->clientError() || ($result->successful() && $result->json('succeeded') === false)) {
                User::whereKey($user->id)->where('highlevel_sync_status', 'deletion_pending')
                    ->update(['highlevel_sync_status' => 'needs_review']);
                return false;
            }

            return $result->successful() && $result->json('succeeded') === true;
        });
    }
}
