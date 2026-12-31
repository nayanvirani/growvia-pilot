<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One problem of the app itself, however often it happened. Written by ErrorLog. */
class AppError extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['first_at' => 'datetime', 'last_at' => 'datetime', 'solved_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
