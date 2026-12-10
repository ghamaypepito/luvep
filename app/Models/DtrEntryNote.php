<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DtrEntryNote extends Model
{
    protected $fillable = ['request_id', 'title', 'body'];

    public function forDisplay(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'body' => $this->body];
    }
}
