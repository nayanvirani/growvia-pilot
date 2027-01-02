<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something that is different than usual, and what people did about it. */
class Problem extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'closed_at' => 'datetime', 'check_on' => 'date:Y-m-d'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
