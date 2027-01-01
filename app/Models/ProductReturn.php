<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product that a buyer sent back. */
class ProductReturn extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'returned_on' => 'date:Y-m-d'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
