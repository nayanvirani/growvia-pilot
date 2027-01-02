<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something true about the whole shop, or a question the AI has for the owner. */
class ShopFact extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'good_until' => 'date:Y-m-d'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
