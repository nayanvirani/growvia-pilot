<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Task extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d'];
    }

    /** The person who does it. Nobody means anyone in the team. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
