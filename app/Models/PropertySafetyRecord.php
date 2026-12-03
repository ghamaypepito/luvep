<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PropertySafetyRecord extends Model
{
    public const CATEGORIES = [
        'smoke_alarm_check' => 'Smoke alarm check',
        'reported_hazard' => 'Reported hazard',
        'inspection' => 'Inspection',
        'repair' => 'Repair',
    ];

    protected $fillable = ['category', 'recorded_on', 'title', 'details', 'recorded_by'];

    protected $casts = ['recorded_on' => 'date:Y-m-d'];
}
