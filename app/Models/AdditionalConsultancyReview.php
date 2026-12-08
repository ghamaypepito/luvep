<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdditionalConsultancyReview extends Model
{
    public $timestamps = false;

    protected $fillable = ['review_key', 'review'];

    protected $casts = ['review' => 'array'];
}
