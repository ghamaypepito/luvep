<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HrEquipmentIssuanceFile extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['contents'];

    protected $casts = ['contents' => 'encrypted'];
}
