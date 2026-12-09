<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PropertyHealthyHomesDocument extends Model
{
    public const DISK = 'tenant_private';

    public const CATEGORIES = [
        'assessment_report' => 'Assessment report',
        'compliance_statement' => 'Compliance statement',
        'supporting_document' => 'Supporting document',
    ];

    protected $fillable = ['category', 'name', 'path', 'mime', 'uploaded_by'];

    protected $hidden = ['path'];
}
