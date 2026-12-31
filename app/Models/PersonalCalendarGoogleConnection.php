<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PersonalCalendarGoogleConnection extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'calendar_id', 'refresh_token'];

    protected $hidden = ['refresh_token'];

    protected $casts = ['refresh_token' => 'encrypted'];
}
