<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectApiKey extends Model
{
    protected $fillable = ['project_id', 'user_id', 'name', 'key_hash', 'permissions', 'revoked_at'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'revoked_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
