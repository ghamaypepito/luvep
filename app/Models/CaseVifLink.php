<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseVifLink extends Model
{
    protected $fillable = [
        'lead_id', 'dependent_id', 'visa_type_id', 'source_type', 'source_id',
        'public_id', 'recipient', 'expires_at', 'sent_at', 'submitted_at', 'created_by',
    ];

    protected $casts = [
        'lead_id' => 'integer', 'dependent_id' => 'integer', 'visa_type_id' => 'integer', 'source_id' => 'integer',
        'expires_at' => 'datetime', 'sent_at' => 'datetime', 'submitted_at' => 'datetime',
    ];
}
