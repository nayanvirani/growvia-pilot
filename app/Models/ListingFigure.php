<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How often one product, or one search word, was shown, opened and bought on a marketplace in some days. */
class ListingFigure extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['from' => 'date:Y-m-d', 'to' => 'date:Y-m-d'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
