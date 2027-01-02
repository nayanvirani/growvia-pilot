<?php

namespace App\Reports;

use App\Models\Approval;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReturn;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** What the shops really sold. Sums stay split by currency, and nothing is estimated. */
class Sales
{
    /** Days before and after a new listing that are compared. */
    private const COMPARE = 28;

    /**
     * Sums per day, or per week for a long time, with the same length of time before it.
     *
     * @param  array{0: string, 1: string}|null  $range  First and last day, instead of the last days
     */
    public static function period(int $days, string $tz, ?int $store = null, ?array $range = null, ?string $brand = null, ?Product $product = null): array
    {
        $end = CarbonImmutable::now($tz)->startOfDay()->addDay();
        if ($range) {
            [$from, $end] = [CarbonImmutable::parse($range[0], $tz)->startOfDay(), CarbonImmutable::parse($range[1], $tz)->startOfDay()->addDay()->min($end)];
            $days = max(1, (int) round($from->diffInDays($end)));
        }
        $step = match (true) {
            $days <= 31 => 1, $days <= 220 => 7, default => 28
        };
        $count = (int) ($range ? ceil($days / $step) : intdiv($days, $step));
        $from ??= $end->subDays($count * $step);
        $length = $range ? $days : $count * $step;
        $starts = [...array_map(fn ($i) => $from->addDays($i * $step), range(0, $count - 1)), $end];
        $utc = array_map(fn ($d) => $d->utc(), $starts);
        $before = [$utc[0]->subDays($length), CarbonImmutable::now('UTC')->min($utc[$count])->subDays($length)];

        // Each order goes into one bar: -1 is the time before, -2 the rest between the two.
        $bar = 'CASE WHEN placed_at < ? THEN -1 WHEN placed_at < ? THEN -2'.str_repeat(' WHEN placed_at < ? THEN %d', $count).' END';
        $bar = sprintf($bar, ...range(0, $count - 1));
        // For one brand only its own lines of an order count, not the whole order.
        $whole = $brand === null && $product === null;
        $source = $whole
            ? Order::whereNotIn('status', Order::LOST)->select(['tenant_id', 'currency', 'total', 'id as order_id'])
            : self::lines($store, $brand, $product)->select(['orders.tenant_id', 'orders.currency', 'order_items.total', 'order_items.order_id']);
        $bars = $source->when($store, fn ($q) => $q->where('orders.store_id', $store))->where('placed_at', '>=', $before[0])->where('placed_at', '<', $utc[$count])
            ->selectRaw("{$bar} as bar", [$before[1], $utc[0], ...array_slice($utc, 1)]);
        $rows = Order::fromSub($bars, 'orders')->groupBy('currency', 'bar')->selectRaw(($whole ? 'currency, bar, COUNT(*) as n,' : 'currency, bar, COUNT(DISTINCT order_id) as n,').' SUM(total) as total')->toBase()->get()->groupBy('currency');

        $pieces = self::lines($store, $brand, $product)->where('placed_at', '>=', $utc[0])->where('placed_at', '<', $utc[$count])->groupBy('currency')->selectRaw('currency, SUM(quantity) as pieces')->toBase()->pluck('pieces', 'currency');
        $first = Order::when($store, fn ($q) => $q->where('store_id', $store))->min('placed_at');

        return [
            // Without orders from the whole time before, a comparison would mislead.
            'comparable' => $first !== null && CarbonImmutable::parse($first, 'UTC')->lte($before[0]), 'days' => $length, 'step' => $step, 'dates' => array_map(fn ($d) => $d->toDateString(), array_slice($starts, 0, $count)),
            'currencies' => $rows->map(function ($group, $currency) use ($count, $pieces, $whole) {
                $group = $group->keyBy('bar');
                $points = array_map(fn ($i) => round((float) ($group[$i]->total ?? 0), 2), range(0, $count - 1));

                $orders = (int) $group->where('bar', '>=', 0)->sum('n');

                return ['currency' => (string) $currency, 'orders' => $orders, 'pieces' => isset($pieces[$currency]) ? (int) $pieces[$currency] : null, 'average' => $whole && $orders ? round(array_sum($points) / $orders, 2) : null, 'total' => round(array_sum($points), 2), 'earlier' => round((float) ($group[-1]->total ?? 0), 2), 'earlier_orders' => (int) ($group[-1]->n ?? 0), 'points' => $points];
            })->sortByDesc('orders')->values()->all(),
            'best' => $product ? [] : self::best($utc[0], $utc[$count], $store, $brand), 'from' => $starts[0]->toDateString(), 'to' => $end->subDay()->toDateString(),
            'refunds' => $whole ? self::refunds($utc[0], $utc[$count], [$starts[0]->toDateString(), $end->subDay()->toDateString()], $store) : null,
            'discounts' => $whole ? self::discounts($utc[0], $utc[$count], $store) : null,
        ];
    }

    /** Sold lines of orders, of one shop, brand or product. */
    private static function lines(?int $store, ?string $brand, ?Product $product): Builder
    {
        return OrderItem::sold()->when($store, fn ($q) => $q->where('orders.store_id', $store))->when($brand !== null, fn ($q) => self::ofBrand($q, $brand))
            ->when($product, fn ($q) => $q->where('orders.store_id', $product->store_id)->where('product_ref', $product->external_id));
    }

    /** Products to choose from: what sold most in half a year. @return list<array{id: int, title: string}> */
    public static function products(): array
    {
        $rows = OrderItem::sold()->where('placed_at', '>=', now()->subDays(180))->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, SUM(quantity) as units')
            ->orderByDesc('units')->orderBy('product_ref')->limit(100)->toBase()->get();
        $found = Product::whereIn('external_id', $rows->pluck('product_ref')->unique())->get(['id', 'store_id', 'external_id', 'title'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");

        return $rows->map(fn ($r) => ($found["{$r->store_id}:{$r->product_ref}"] ?? null)?->only(['id', 'title']))->filter()->values()->all();
    }

    private static function ofBrand(Builder $q, string $brand): Builder
    {
        return $q->whereExists(fn ($p) => $p->from('products')->whereColumn('products.tenant_id', 'orders.tenant_id')->whereColumn('products.store_id', 'orders.store_id')->whereColumn('products.external_id', 'order_items.product_ref')->where('products.brand', $brand));
    }

    /** Orders paid back in full, and money given back for single products. An order that was paid back in part already counts with the rest only. @return list<array{currency: string, total: float, cases: int}> */
    private static function refunds(CarbonImmutable $from, CarbonImmutable $to, array $dates, ?int $store): array
    {
        $whole = Order::whereIn('status', ['refunded', 'fully refunded'])->when($store, fn ($q) => $q->where('store_id', $store))->where('placed_at', '>=', $from)->where('placed_at', '<', $to)->groupBy('currency')->selectRaw('currency, COUNT(*) as n, SUM(total) as total')->toBase()->get();
        $parts = ProductReturn::join('stores', 'stores.id', '=', 'product_returns.store_id')->when($store, fn ($q) => $q->where('product_returns.store_id', $store))->whereNotNull('amount')->whereBetween('returned_on', $dates)
            ->groupBy('stores.currency')->selectRaw('stores.currency as currency, COUNT(*) as n, SUM(amount) as total')->toBase()->get();

        return $whole->concat($parts)->groupBy('currency')->map(fn ($g, $currency) => ['currency' => (string) $currency, 'total' => round((float) $g->sum('total'), 2), 'cases' => (int) $g->sum('n')])->sortByDesc('cases')->values()->all();
    }

    /**
     * Coupons and discounts of orders that count. A price that was simply lowered is not one of them.
     *
     * @return list<array{currency: string, total: float, orders: int, part: float, unknown: int}>
     */
    private static function discounts(CarbonImmutable $from, CarbonImmutable $to, ?int $store): array
    {
        return Order::whereNotIn('status', Order::LOST)->when($store, fn ($q) => $q->where('store_id', $store))->where('placed_at', '>=', $from)->where('placed_at', '<', $to)->groupBy('currency')
            ->selectRaw('currency, SUM(discount) as off, SUM(CASE WHEN discount IS NOT NULL THEN total ELSE 0 END) as paid, SUM(CASE WHEN discount > 0 THEN 1 ELSE 0 END) as n, SUM(CASE WHEN discount IS NULL THEN 1 ELSE 0 END) as unknown_n')->toBase()->get()
            ->filter(fn ($r) => $r->off !== null)->map(fn ($r) => ['currency' => (string) $r->currency, 'total' => round((float) $r->off, 2), 'orders' => (int) $r->n, 'part' => $r->off + $r->paid > 0 ? round(100 * $r->off / ($r->off + $r->paid), 1) : 0.0, 'unknown' => (int) $r->unknown_n])
            ->sortByDesc('orders')->values()->all();
    }

    /** The products sold most often. */
    private static function best(CarbonImmutable $from, CarbonImmutable $to, ?int $store, ?string $brand): array
    {
        $rows = OrderItem::sold()->when($brand !== null, fn ($q) => self::ofBrand($q, $brand))->when($store, fn ($q) => $q->where('orders.store_id', $store))->where('placed_at', '>=', $from)->where('placed_at', '<', $to)->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref', 'currency')
            ->selectRaw('orders.store_id, product_ref, currency, MAX(order_items.title) as title, SUM(quantity) as units, SUM(order_items.total) as total')
            ->orderByDesc('units')->orderBy('product_ref')->limit(10)->toBase()->get();
        $products = Product::whereIn('external_id', $rows->pluck('product_ref')->unique())->get(['id', 'store_id', 'external_id', 'title', 'score'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");

        return $rows->map(function ($r) use ($products) {
            $p = $products["{$r->store_id}:{$r->product_ref}"] ?? null;

            return ['id' => $p?->id, 'title' => $p->title ?? $r->title, 'score' => $p?->score, 'units' => (int) $r->units, 'total' => (float) $r->total, 'currency' => $r->currency];
        })->all();
    }

    /** Pieces sold before and after each newest listing change, over equally long times. */
    public static function listings(): array
    {
        $changes = Approval::where('action_type', 'publish_product')->where('status', 'executed')->whereNull('undone_at')->whereBetween('executed_at', [now()->subDays(180), now()->subDays(7)])
            ->latest('executed_at')->limit(60)->get(['id', 'payload', 'executed_at'])->unique(fn ($a) => $a->payload['product_id'])->take(10);
        $products = Product::whereIn('id', $changes->map(fn ($a) => $a->payload['product_id']))->get(['id', 'store_id', 'external_id', 'title'])->keyBy('id');
        $first = Order::whereIn('store_id', $products->pluck('store_id')->unique())->groupBy('store_id')->selectRaw('store_id, MIN(placed_at) as first')->toBase()->pluck('first', 'store_id');
        $rows = [];
        foreach ($changes as $change) {
            $product = $products[$change->payload['product_id']] ?? null;
            if (! $product || ! isset($first[$product->store_id])) {
                continue; // The shop reports no orders, so there is nothing to compare.
            }
            $at = CarbonImmutable::instance($change->executed_at);
            $days = min(self::COMPARE, (int) $at->diffInDays(now()));
            $sum = OrderItem::sold()->where('orders.store_id', $product->store_id)->where('product_ref', $product->external_id)->where('placed_at', '>=', $at->subDays($days))->where('placed_at', '<', $at->addDays($days))
                ->selectRaw('COALESCE(SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END), 0) as earlier, COALESCE(SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END), 0) as later', [$at, $at])->toBase()->first();
            $rows[] = ['id' => $product->id, 'title' => $product->title, 'changed_at' => $change->executed_at, 'days' => $days, 'before' => $at->subDays($days)->gte($first[$product->store_id]) ? (int) $sum->earlier : null, 'after' => (int) $sum->later];
        }

        return $rows;
    }
}
