<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantDocument extends Model
{
    public const CATEGORIES = ['passport', 'visa', 'tenancy_agreement', 'inspection_report', 'move_in_condition_report', 'other'];

    protected $fillable = ['category', 'name', 'path', 'size', 'uploaded_by', 'media_file_id', 'media_target_key'];

    protected $hidden = ['path'];

    public static function authorizeStaff(User $user): void
    {
        abort_unless($user->isAdmin() || $user->hasRole('accommodation'), 403);
    }
}
