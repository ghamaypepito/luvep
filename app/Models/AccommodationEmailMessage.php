<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccommodationEmailMessage extends Model
{
    protected $fillable = [
        'direction', 'message_id', 'provider_message_id', 'record_type', 'record_id',
        'address', 'subject', 'body', 'review_reason', 'reviewed_by', 'occurred_at',
    ];

    protected $casts = ['occurred_at' => 'datetime', 'record_id' => 'integer'];
}
