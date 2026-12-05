<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PropertyDocumentReview extends Model
{
    public const STATUSES = [
        'awaiting_documents' => 'Awaiting documents',
        'ready_for_review' => 'Ready for review',
        'follow_up_required' => 'Follow-up required',
        'reviewed' => 'Reviewed',
    ];

    protected $fillable = ['status', 'checked_on', 'updated_by', 'staff_name', 'follow_up'];

    protected $casts = ['checked_on' => 'date:Y-m-d'];
}
