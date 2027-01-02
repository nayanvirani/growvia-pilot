<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use BelongsToTenant;

    /** Orders that brought no money, in the words of each shop system. */
    public const LOST = ['cancelled', 'canceled', 'failed', 'refunded', 'fully refunded', 'voided', 'expired', 'trash'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    protected function casts(): array
    {
        return ['placed_at' => 'datetime', 'send_by' => 'datetime', 'sent_at' => 'datetime', 'arrive_by' => 'datetime', 'arrived_at' => 'datetime', 'cancelled_at' => 'datetime', 'total' => 'decimal:2', 'discount' => 'decimal:2'];
    }
}
