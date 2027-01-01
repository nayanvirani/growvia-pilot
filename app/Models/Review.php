<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a buyer wrote. The name of the buyer is never saved. */
class Review extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['topics' => 'array', 'answered_at' => 'datetime', 'written_on' => 'date:Y-m-d'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
