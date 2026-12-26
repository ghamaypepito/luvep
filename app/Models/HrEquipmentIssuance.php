<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrEquipmentIssuance extends Model
{
    public const DECLARATION = 'I confirm that I received the equipment and accessories listed above in the condition recorded. I understand that the equipment remains company property, and I agree to take reasonable care of it. I will return the equipment and its accessories when requested or when my employment ends.';

    public const CONSENT = 'I have read and accept the declaration above, and I intend to sign this acknowledgement electronically.';

    protected $guarded = ['id'];

    protected $hidden = ['signed_pdf'];

    protected $casts = ['snapshot' => 'array', 'signed_at' => 'datetime', 'signed_pdf' => 'encrypted'];

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(HrEquipment::class, 'hr_equipment_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'hr_employee_id');
    }
}
