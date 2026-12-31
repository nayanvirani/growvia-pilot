<?php

namespace App\Catalog;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\Audit;
use Carbon\CarbonImmutable;

/** Which products run out soon at the speed they sell now. Only for shops that report stock and orders. */
class Stock
{
    /** Days of sales that are looked at, and the fewest needed to say anything. */
    private const DAYS = 28;

    private const FEWEST = 14;

    /** Fewer pieces than this are chance, not a speed. */
    private const PIECES = 3;

    /** Warn when the stock lasts this many days or less, and suggest enough for this many. */
    public const SOON = 14;

    public const ENOUGH = 30;

    /** @return list<array> The most urgent first. */
    public static function runningOut(): array
    {
        $from = CarbonImmutable::now()->subDays(self::DAYS);
        $first = Order::groupBy('store_id')->selectRaw('store_id, MIN(placed_at) as first')->toBase()->pluck('first', 'store_id');
        $sold = OrderItem::sold()->where('placed_at', '>=', $from)->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')
            ->havingRaw('SUM(quantity) >= ?', [self::PIECES])->selectRaw('orders.store_id as sold_store, product_ref, SUM(quantity) as units');
        $rows = Product::joinSub($sold->toBase(), 'sold', fn ($j) => $j->on('sold.sold_store', '=', 'products.store_id')->on('sold.product_ref', '=', 'products.external_id'))
            ->where('products.status', 'active')->whereNotNull('products.stock')
            ->get(['products.id', 'products.store_id', 'products.title', 'products.stock', 'products.stock_warned_at', 'sold.units']);

        $list = [];
        foreach ($rows as $p) {
            $days = min(self::DAYS, (int) CarbonImmutable::parse($first[$p->store_id], 'UTC')->diffInDays(now()));
            if ($days < self::FEWEST) {
                continue; // Too little history: a guess would mislead.
            }
            $stock = max(0, $p->stock);
            $left = (int) floor($stock * $days / $p->units);
            if ($left <= self::SOON) {
                $list[] = ['id' => $p->id, 'title' => $p->title, 'stock' => $stock, 'units' => (int) $p->units, 'days' => $days, 'left' => $left, 'order' => max(1, (int) ceil($p->units * self::ENOUGH / $days) - $stock), 'warned_at' => $p->stock_warned_at];
            }
        }
        usort($list, fn ($a, $b) => [$a['left'], -$a['units']] <=> [$b['left'], -$b['units']]);

        return $list;
    }

    /** One notice for everything new. The same product is not mentioned again for two weeks. */
    public static function warn(): int
    {
        $new = array_values(array_filter(self::runningOut(), fn ($p) => ! $p['warned_at'] || CarbonImmutable::parse($p['warned_at'], 'UTC')->lt(now()->subDays(14))));
        if (! $new) {
            return 0;
        }
        // Without touching updated_at: the listing itself did not change.
        Product::whereIn('id', array_column($new, 'id'))->toBase()->update(['stock_warned_at' => now()]);
        $name = mb_strimwidth($new[0]['title'], 0, 90, '…');
        $more = count($new) - 1;
        Audit::alert(match (true) {
            $more > 0 => "{$name} and {$more} more ".($more === 1 ? 'product' : 'products').' sell fast and may run out within two weeks.',
            $new[0]['stock'] === 0 => "{$name} sells well and is out of stock.",
            default => "{$name} sells fast and may run out within two weeks.",
        }, 'warning', '/products/restock');

        return count($new);
    }
}
