<?php

namespace App\Support;

final class UnifiedCrmAccess
{
    public static function enabled(): bool
    {
        return app()->environment('local', 'production', 'staging')
            && config('services.unified_crm.enabled');
    }
}
