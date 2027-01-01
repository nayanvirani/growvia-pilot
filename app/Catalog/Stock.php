<?php

namespace App\Catalog;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SetPart;
use App\Models\Store;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Which products run out soon at the speed they sell now, and which do not sell at all. Only for shops that report stock and orders. */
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

    /** Days without a sale after which a product counts as not selling. */
    public const STILL = 60;

    /**
     * A product for sale in several places has one stock: the one of the connected shop, or else the largest that is known.
     * What sets need is counted for the products inside.
     *
     * @return list<array> The most urgent first.
     */
    public static function runningOut(): array
    {
        $from = CarbonImmutable::now()->subDays(self::DAYS);
        $history = Order::groupBy('store_id')->selectRaw('store_id, MIN(placed_at) as first')->toBase()->pluck('first', 'store_id')->map(fn ($at) => min(self::DAYS, (int) CarbonImmutable::parse($at, 'UTC')->diffInDays(now())));
        $sold = OrderItem::sold()->where('placed_at', '>=', $from)->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')
            ->selectRaw('orders.store_id as sold_store, product_ref, SUM(quantity) as units');
        $rows = Product::joinSub($sold->toBase(), 'sold', fn ($j) => $j->on('sold.sold_store', '=', 'products.store_id')->on('sold.product_ref', '=', 'products.external_id'))
            ->where('products.status', 'active')->toBase()->get(['products.id', 'products.same_as', 'products.store_id', 'sold.units']);
        $sets = SetPart::join('products', 'products.id', '=', 'set_parts.part_id')->toBase()->get(['set_parts.product_id', 'set_parts.quantity', 'products.id', 'products.same_as'])->groupBy('product_id');

        $need = [];
        foreach ($rows as $r) {
            $days = $history[$r->store_id];
            if ($days < self::FEWEST) {
                continue; // Too little history: a guess would mislead.
            }
            foreach ($sets[$r->id] ?? [(object) ['id' => $r->id, 'same_as' => $r->same_as, 'quantity' => 1]] as $part) {
                $key = $part->same_as ?? $part->id;
                $need[$key]['units'] = ($need[$key]['units'] ?? 0) + $r->units * $part->quantity;
                $need[$key]['days'] = max($need[$key]['days'] ?? 0, $days);
            }
        }
        $need = array_filter($need, fn ($n) => $n['units'] >= self::PIECES);
        $stock = collect();
        foreach (array_chunk(array_keys($need), 500) as $keys) {
            $stock = $stock->concat(Product::join('stores', 'stores.id', '=', 'products.store_id')->where('products.status', 'active')->whereNotNull('products.stock')->where(fn ($q) => $q->whereIn('products.id', $keys)->orWhereIn('products.same_as', $keys))
                ->toBase()->get(['products.id', 'products.same_as', 'products.title', 'products.stock', 'products.stock_warned_at', 'stores.mode']));
        }
        $list = [];
        foreach ($stock->groupBy(fn ($p) => $p->same_as ?? $p->id) as $key => $places) {
            $p = $places->sortBy([fn ($a, $b) => ($a->mode === 'live' ? 0 : 1) <=> ($b->mode === 'live' ? 0 : 1), fn ($a, $b) => $b->stock <=> $a->stock])->first();
            ['units' => $units, 'days' => $days] = $need[$key];
            $have = max(0, $p->stock);
            $left = (int) floor($have * $days / $units);
            if ($left <= self::SOON) {
                $list[] = ['id' => $p->id, 'title' => $p->title, 'stock' => $have, 'units' => (int) $units, 'days' => $days, 'left' => $left, 'order' => max(1, (int) ceil($units * self::ENOUGH / $days) - $have), 'warned_at' => $p->stock_warned_at];
            }
        }
        usort($list, fn ($a, $b) => [$a['left'], -$a['units']] <=> [$b['left'], -$b['units']]);

        return $list;
    }

    /** Products in stock that nobody bought for a while, the most money first. */
    public static function standingStill(): Builder
    {
        $since = CarbonImmutable::now()->subDays(self::STILL);
        $bought = OrderItem::sold()->where('placed_at', '>=', $since)->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')->select(['orders.store_id as sold_store', 'product_ref'])->toBase();

        // Without orders from the whole time, or with an old copy of the shop, "not sold" would be a guess.
        $shops = Store::where('status', 'connected')->where('last_synced_at', '>=', now()->subDays(3))->pluck('id')
            ->filter(fn ($id) => OrderItem::sold()->where('orders.store_id', $id)->whereNotNull('product_ref')->where('placed_at', '<=', $since)->exists());

        return Product::whereIn('products.store_id', $shops)
            ->leftJoinSub($bought, 'bought', fn ($j) => $j->on('bought.sold_store', '=', 'products.store_id')->on('bought.product_ref', '=', 'products.external_id'))->whereNull('bought.product_ref')
            ->where('products.status', 'active')->where('products.stock', '>', 0)
            // New products need time. Those that came with the first import can be older than they look here.
            ->where(fn ($q) => $q->where('products.created_at', '<=', $since)->orWhereExists(fn ($s) => $s->from('sync_runs')->whereColumn('sync_runs.store_id', 'products.store_id')->where('resource', 'products')->where('initial', true)->whereColumn('sync_runs.finished_at', '>=', 'products.created_at')))
            ->select(['products.id', 'products.store_id', 'products.external_id', 'products.title', 'products.stock', 'products.price', 'products.currency', 'products.score'])
            ->orderByRaw('COALESCE(products.price, 0) * products.stock DESC')->orderBy('products.id');
    }

    /** Adds the day of the last sale, for the few products on one page. */
    public static function lastSold(Collection $products): void
    {
        $last = OrderItem::sold()->whereIn('orders.store_id', $products->pluck('store_id')->unique())->whereIn('product_ref', $products->pluck('external_id'))
            ->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, MAX(placed_at) as at')->toBase()->get()->keyBy(fn ($r) => "{$r->store_id}:{$r->product_ref}");
        $products->each(fn ($p) => $p->last_sold = $last["{$p->store_id}:{$p->external_id}"]->at ?? null);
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
