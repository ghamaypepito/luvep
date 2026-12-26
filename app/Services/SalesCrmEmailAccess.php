<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\User;
use App\Services\Ghl\UnifiedCrmConnection;

class SalesCrmEmailAccess
{
    public function __construct(private UnifiedCrmConnection $connection) {}

    public function available(?User $user, Lead $lead): bool
    {
        return \App\Support\UnifiedCrmAccess::enabled() && ! request()->attributes->has('user_view_actor')
            && $user?->role === 'sales' && $user->is_active
            && $user->highlevel_access && $user->highlevel_sync_status === 'active'
            && $user->highlevel_sender_email
            && $this->connection->sender($user) === $user->highlevel_sender_email
            && (int) $lead->assigned_to === (int) $user->id
            && filter_var(trim((string) $lead->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function validateRecipients(Lead $lead, array $input): void
    {
        abort_if(($input['mode'] ?? 'new') === 'forward' || ! empty($input['cc']) || ! empty($input['bcc'])
            || strcasecmp(trim($input['to'] ?? ''), trim((string) $lead->email)) !== 0, 422,
            'Sales email can only be sent directly to this assigned contact.');
    }

    public function authorize(User $user, Lead $lead): void
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled(), 404);
        abort_unless($this->available($user, $lead), 403);
        abort_unless($this->connection->checkStaffMembership($user) === 'verified', 403,
            'Luvep could not verify your HighLevel staff access.');
    }
}
