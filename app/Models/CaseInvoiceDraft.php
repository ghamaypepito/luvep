<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseInvoiceDraft extends Model
{
    protected $guarded = [];

    protected $hidden = ['pdf'];

    protected $casts = [
        'options' => 'array',
        'invoice' => 'array',
        'sent_at' => 'datetime',
    ];
}
