<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EnglishInstructor extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'email', 'phone'];

    public function classes(): HasMany
    {
        return $this->hasMany(EnglishClass::class);
    }
}
