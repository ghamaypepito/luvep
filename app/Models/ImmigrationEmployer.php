<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImmigrationEmployer extends Model
{
    public const STAGES = [
        'onboarding' => 'Onboarding',
        'accreditation' => 'Accreditation in progress',
        'accredited' => 'Accredited',
        'inactive' => 'Inactive',
    ];

    protected $fillable = [
        'legal_name', 'trading_name', 'employer_identifier', 'business_activity',
        'accreditation_type', 'accreditation_expires_on', 'approved_positions',
        'contact_name', 'contact_email', 'stage', 'internal_notes',
    ];

    protected function casts(): array
    {
        return ['accreditation_expires_on' => 'date:Y-m-d'];
    }

    public function jobChecks(): HasMany
    {
        return $this->hasMany(ImmigrationJobCheck::class, 'employer_id');
    }

    public function portalAccount(): HasOne
    {
        return $this->hasOne(User::class, 'immigration_employer_id');
    }
}
