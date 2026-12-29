<?php

namespace App\Support;

final class UnifiedCrmAccess
{
    public static function staff(?\App\Models\User $user): bool
    {
        return $user && $user->is_active && ! $user->trashed() && ! $user->affiliate_company_representative
            && in_array($user->role, config('hr.internal_roles'), true);
    }

    public static function enabled(): bool
    {
        return app()->environment('local', 'production', 'staging')
            && config('services.unified_crm.enabled');
    }
}
