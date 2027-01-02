<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A phone or browser where a person wants messages from one workspace. */
class PushDevice extends Model
{
    use BelongsToTenant;

    protected $hidden = ['endpoint'];

    protected function casts(): array
    {
        return ['kinds' => 'array', 'quiet' => 'boolean', 'sent_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
