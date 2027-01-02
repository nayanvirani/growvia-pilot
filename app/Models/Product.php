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
        return ['images' => 'array', 'tags' => 'array', 'collections' => 'array', 'specs' => 'array', 'options' => 'array', 'facts' => 'array', 'not_true' => 'array', 'price' => 'decimal:2', 'unit_cost' => 'decimal:2', 'stock_warned_at' => 'datetime'];
    }

    /** The brand is one of the facts a shop sends. It gets its own place, so that figures can be filtered by it. */
    protected static function booted(): void
    {
        static::saving(function (self $p) {
            if ($p->isDirty('specs')) {
                $fact = array_find($p->specs ?? [], fn ($s) => in_array(mb_strtolower($s['name'] ?? ''), ['brand', 'vendor'], true) && is_scalar($s['value'] ?? null) && trim((string) $s['value']) !== '');
                $p->brand = $fact ? mb_substr(trim((string) $fact['value']), 0, 120) : null;
            }
        });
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
