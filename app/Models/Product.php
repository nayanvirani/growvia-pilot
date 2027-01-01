<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['images' => 'array', 'collections' => 'array', 'specs' => 'array', 'options' => 'array', 'facts' => 'array', 'not_true' => 'array', 'price' => 'decimal:2', 'unit_cost' => 'decimal:2', 'stock_warned_at' => 'datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function lowStock(): bool
    {
        return $this->stock !== null && $this->stock <= config('growvia.low_stock_threshold');
    }
}
