<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['placed_at' => 'datetime', 'total' => 'decimal:2'];
    }
}
