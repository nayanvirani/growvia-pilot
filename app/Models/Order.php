<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use BelongsToTenant;

    /** Orders that brought no money, in the words of each shop system. */
    public const LOST = ['cancelled', 'canceled', 'failed', 'refunded', 'fully refunded', 'voided', 'expired', 'trash'];

    protected function casts(): array
    {
        return ['placed_at' => 'datetime', 'total' => 'decimal:2'];
    }
}
