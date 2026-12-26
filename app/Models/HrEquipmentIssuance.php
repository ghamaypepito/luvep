<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrEquipmentIssuance extends Model
{
    public const DECLARATION = 'I confirm that I received the equipment and accessories listed above in the condition recorded. I understand that the equipment remains company property, and I agree to take reasonable care of it. I will return the equipment and its accessories when requested or when my employment ends.';

    public const CONSENT = 'I have read and accept the declaration above, and I intend to sign this acknowledgement electronically.';

    protected $guarded = ['id'];

    protected $hidden = ['signed_pdf'];

    protected $casts = ['snapshot' => 'array', 'signed_at' => 'datetime', 'signed_pdf' => 'encrypted'];

    public const DETAILS = [
        'make' => 'Make', 'model' => 'Model', 'purchased_at' => 'Date purchased', 'processor' => 'Processor',
        'ram' => 'RAM', 'storage' => 'Storage capacity', 'operating_system' => 'Operating system',
        'connection' => 'Connection type', 'screen_size' => 'Screen size', 'resolution' => 'Resolution',
        'imei' => 'IMEI number', 'mobile_number' => 'Assigned mobile / SIM number', 'charger' => 'Charger included',
        'bag' => 'Laptop bag included', 'power_cable' => 'Power cable included', 'display_cable' => 'Display cable included',
        'sim_card' => 'SIM card included', 'specifications' => 'Specifications', 'accessories' => 'Accessories',
        'notes' => 'Notes', 'expected_return' => 'Expected return',
    ];

    public function details(): array
    {
        $details = [];
        foreach (self::DETAILS as $key => $label) {
            $value = $this->snapshot['details'][$key] ?? null;
            if (filled($value)) {
                $details[$label] = $value;
            }
        }

        return $details;
    }

    public function files(): HasMany
    {
        return $this->hasMany(HrEquipmentIssuanceFile::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(HrEquipment::class, 'hr_equipment_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'hr_employee_id');
    }
}
