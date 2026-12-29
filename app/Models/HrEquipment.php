<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HrEquipment extends Model
{
    protected $table = 'hr_equipment';

    protected $guarded = ['id'];

    protected $casts = ['version' => 'integer', 'issued_at' => 'datetime', 'returned_at' => 'datetime', 'details' => 'array'];

    public function latestIssuance(): HasOne
    {
        return $this->hasOne(HrEquipmentIssuance::class)->latestOfMany();
    }

    public function employee()
    {
        return $this->belongsTo(HrEmployee::class, 'hr_employee_id');
    }
}
