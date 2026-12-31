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
        return static::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotIn('orders.status', Order::LOST)->where('quantity', '>', 0);
    }
}
