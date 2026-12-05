<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaFile extends Model
{
    protected $guarded = [];

    protected $hidden = ['file_path', 'sha256', 'actor_key', 'upload_key'];

    protected $casts = ['size' => 'integer'];

    public function displayName(): string
    {
        return $this->display_name ?? $this->original_name;
    }

    public function scopeMatchingName($query, string $search)
    {
        return $query->where(fn ($names) => $names->where('display_name', 'like', "%{$search}%")
            ->orWhere('original_name', 'like', "%{$search}%"));
    }

    public function folder()
    {
        return $this->belongsTo(MediaFolder::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function documents()
    {
        return $this->hasMany(LeadDocument::class, 'media_file_id');
    }
}
