<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DtrEntry extends Model
{
    protected $fillable = [
        'user_id', 'work_date', 'time_in', 'time_out', 'tasks', 'remarks',
    ];

    protected $casts = [
        'work_date' => 'date',
        'tasks' => 'array',
        'hr_version' => 'integer',
        'submitted_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(DtrEntryNote::class)->orderBy('id');
    }
}
