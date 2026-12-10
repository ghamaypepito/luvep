<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImmigrationEmployerDocument extends Model
{
    public const CATEGORIES = [
        'accreditation' => 'Accreditation evidence',
        'engagement' => 'Engagement letter',
        'invoice' => 'Invoice',
        'inz1279' => 'INZ 1279 declaration',
        'approval' => 'INZ Job Check approval',
        'job_description' => 'Job description',
        'candidate_cv' => 'Candidate CV',
        'advertising' => 'Advertising evidence',
    ];

    public const SECTIONS = [
        'engagement' => ['engagement'],
        'invoice' => ['invoice'],
        'inz-forms' => ['inz1279', 'approval'],
    ];

    protected $fillable = ['employer_id', 'job_check_id', 'uploaded_by', 'category', 'original_name', 'storage_path'];

    protected $hidden = ['storage_path', 'uploaded_by', 'updated_at'];

    public function employer(): BelongsTo
    {
        return $this->belongsTo(ImmigrationEmployer::class);
    }

    public function jobCheck(): BelongsTo
    {
        return $this->belongsTo(ImmigrationJobCheck::class);
    }
}
