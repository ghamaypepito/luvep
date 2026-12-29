<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccommodationHomeEnquiry extends Model
{
    public const SOURCE = 'Help Me Find a Home';

    public const OTHER_SUBURB = 'Other suburb or area';

    public const SUBURBS = [
        'Albany', 'Glenfield', 'Hobsonville', 'Westgate', 'Henderson', 'Kelston',
        'New Lynn', 'Onehunga', 'Mount Roskill', 'Papatoetoe', self::OTHER_SUBURB,
    ];

    public const FURNISHING = ['Fully furnished', 'Unfurnished', 'Either is fine'];

    public const BUDGETS = [200, 300, 400, 500, 600, 700, 800, 900, 1000];

    public const STAYS = ['Short-term (under 12 months)', 'Long-term (12 months or more)'];

    protected $fillable = [
        'submission_token', 'full_name', 'email', 'phone', 'suburbs', 'other_suburb',
        'home_size', 'household_size', 'furnishing', 'weekly_budget', 'move_in_date',
        'stay_duration', 'requirements', 'source',
    ];

    protected $hidden = ['submission_token'];

    protected $casts = ['suburbs' => 'array', 'household_size' => 'integer', 'weekly_budget' => 'integer', 'move_in_date' => 'date:Y-m-d'];
}
