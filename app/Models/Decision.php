<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What somebody decided, why, and what came of it. */
class Decision extends Model
{
    use BelongsToTenant;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['options' => 'array', 'check_on' => 'date:Y-m-d', 'low' => 'float', 'high' => 'float', 'before' => 'float', 'after' => 'float'];
    }
}
