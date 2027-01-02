<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A “what if” somebody saved, and later what really happened. */
class Scenario extends Model
{
    use BelongsToTenant;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array', 'started_on' => 'date:Y-m-d', 'check_on' => 'date:Y-m-d', 'after' => 'float'];
    }
}
