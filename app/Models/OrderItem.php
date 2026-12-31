<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['total' => 'decimal:2'];
    }

    /** Joined with its order, without orders that brought no money. */
    public static function sold(): Builder
    {
        return static::query()
            // Naming the workspace on both sides lets the database read only its orders.
            ->join('orders', fn ($j) => $j->on('orders.id', '=', 'order_items.order_id')->on('orders.tenant_id', '=', 'order_items.tenant_id'))
            ->whereNotIn('orders.status', Order::LOST)->where('quantity', '>', 0);
    }
}
