<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PersonalCalendarTask extends Model
{
    public const TIMEZONE = 'Pacific/Auckland';

    protected $fillable = ['user_id', 'title', 'due_on', 'completed_at'];

    protected $casts = ['due_on' => 'immutable_date:Y-m-d', 'completed_at' => 'immutable_datetime'];
}
