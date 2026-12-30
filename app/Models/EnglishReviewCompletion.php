<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnglishReviewCompletion extends Model
{
    public $timestamps = false;

    protected $fillable = ['lead_id', 'recorded_by', 'recorded_at'];

    protected $casts = ['recorded_at' => 'datetime'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
