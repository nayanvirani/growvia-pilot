<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\Approval;
use App\Models\CashEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;

/** The few figures every “what if” starts from, each with where it comes from. A simple picture of the shop, not the shop itself. No AI. */
class ShopModel
{
    public const DAYS = 30;

    /** How much fewer pieces sell when the price goes up by 1%, as long as nobody knows better. */
    public const REACTION = -1.0;

    /** A month with fewer pieces says nothing about a price. */
    private const PIECES = 10;

    /** @param bool $money Whether this person may see what was entered for the bank account. */
    public static function show(Tenant $tenant, bool $money): array
    {
        $b = self::basis($tenant);
        $o = $tenant->outlook ?? [];
        $r = self::reaction();
        $set = $tenant->pricing !== null;
        $old = Store::where('status', '!=', 'disconnected')->get(['name', 'mode', 'last_synced_at'])->filter(fn ($s) => $s->last_synced_at?->lt(now()->subDays(7)))->map(fn ($s) => ['name' => $s->name, 'days' => (int) $s->last_synced_at->diffInDays(now())])->values()->all();
        $percent = fn (?float $share) => $share === null ? null : round(100 * $share, 1).'% of sales';
        $part = fn (string $name, string|float|null $value, string $from, string $trust, ?string $link = null) => ['name' => $name, 'value' => $value, 'from' => $value === null ? null : $from, 'trust' => $value === null ? 'missing' : $trust, 'link' => $link];
        $fixed = $money ? -CashEntry::where('amount', '<', 0)->where('every', 'month')->sum('amount') : 0;
        $parts = [
            $part('Sales in 30 days', $b['orders'] ? $b['sales'] : null, 'Your orders', 'measured', '/connect'),
            $part('What products cost', $percent($b['goods']), 'You entered it', 'yours', '/products/prices'),
            $part('Fees', $percent($set || $b['real_fees'] ? $b['fees'] : null), $b['real_fees'] ? 'Reports' : 'You entered it', $b['real_fees'] ? 'measured' : 'yours', '/products/prices'),
            $part('Delivery', $percent($set || $b['real_delivery'] ? $b['delivery'] : null), $b['real_delivery'] ? 'Reports' : 'You entered it', $b['real_delivery'] ? 'measured' : 'yours', '/products/prices'),
            $part('Ads in 30 days', $b['ads'], 'Your ad accounts and reports', 'measured', '/connect'),
            $part('How buyers react to prices', $r['n'] ? ($r['e'] > -0.7 ? 'Weak' : ($r['e'] > -1.5 ? 'Medium' : 'Strong')) : null, $r['n'] === 1 ? '1 price change' : "{$r['n']} price changes", 'guess'),
            $part('Days until new pieces arrive', isset($o['lead_days']) ? (string) $o['lead_days'] : null, 'You entered it', 'yours', '/forecast/products'),
            $part('Parcels your team can pack in a day', isset($o['pack']) ? (string) $o['pack'] : null, 'You entered it', 'yours'),
            ...($money ? [$part('Rent, wages and the like, each month', $fixed > 0 ? round($fixed) : null, 'You entered it', 'yours', '/money')] : []),
        ];
        $known = count(array_filter($parts, fn ($p) => $p['trust'] !== 'missing'));

        return ['currency' => $b['currency'], 'parts' => $parts, 'known' => $known, 'all' => count($parts), 'old' => $old, 'checked_on' => $o['model_on'] ?? null, 'pack' => $o['pack'] ?? null, 'stays' => $b['stays'] === null ? null : round(100 * $b['stays'], 1)];
    }

    /**
     * Shares of the sales of the last 30 days. "stays" is what is left of each sale before ads and rent, or null when a part is missing.
     *
     * @return array{currency: string, orders: int, sales: float, goods: ?float, fees: float, delivery: float, tax: float, real_fees: bool, real_delivery: bool, ads: ?float, stays: ?float}
     */
    public static function basis(Tenant $tenant): array
    {
        $r = Prices::rules($tenant);
        $o = Order::whereNotIn('status', Order::LOST)->where('currency', $r['currency'])->where('placed_at', '>=', now()->subDays(self::DAYS))
            ->selectRaw('COUNT(*) as n, SUM(total) as sales, SUM(fee) as fee, SUM(CASE WHEN fee IS NOT NULL THEN total ELSE 0 END) as fee_of, SUM(delivery) as delivery, SUM(CASE WHEN delivery IS NOT NULL THEN total ELSE 0 END) as delivery_of')->toBase()->first();
        $sales = (float) $o->sales;
        $items = OrderItem::sold()->where('orders.currency', $r['currency'])->where('placed_at', '>=', now()->subDays(self::DAYS))
            ->leftJoin('products', fn ($j) => $j->on('products.store_id', '=', 'orders.store_id')->on('products.external_id', '=', 'order_items.product_ref'))
            ->selectRaw('SUM(order_items.quantity) as pieces, SUM(CASE WHEN products.unit_cost IS NOT NULL THEN order_items.total ELSE 0 END) as known, SUM(products.unit_cost * order_items.quantity) as cost')->toBase()->first();
        $known = (float) $items->known;
        // Costs of a small part of the sales say little about the rest.
        $goods = $sales > 0 && $known >= 0.5 * $sales ? (float) $items->cost / $known : null;
        $pieces = (int) $items->pieces;
        $fees = $o->fee_of > 0 ? $o->fee / $o->fee_of : $r['fee_percent'] / 100 + ($sales > 0 ? $r['fee_fixed'] * $pieces / $sales : 0);
        $delivery = $o->delivery_of > 0 ? $o->delivery / $o->delivery_of : ($sales > 0 ? $r['shipping'] * $pieces / $sales : 0);
        $tax = 1 - 1 / (1 + $r['tax'] / 100);
        $ads = array_find(Figures::ads() ?? [], fn ($a) => $a['currency'] === $r['currency']);

        return ['currency' => $r['currency'], 'orders' => (int) $o->n, 'sales' => round($sales, 2), 'goods' => $goods, 'fees' => (float) $fees, 'delivery' => (float) $delivery, 'tax' => $tax, 'real_fees' => $o->fee_of > 0, 'real_delivery' => $o->delivery_of > 0,
            'ads' => $ads ? (float) $ads['spend'] : null, 'stays' => $goods === null || $tenant->pricing === null && ! $o->fee_of ? null : 1 - $tax - $goods - $fees - $delivery];
    }

    /**
     * What earlier price changes did to the pieces sold, next to the rest of the shop. -1 means: 10% dearer, 10% fewer pieces.
     *
     * @return array{n: int, e: float}
     */
    public static function reaction(): array
    {
        $found = [];
        $changes = Approval::where('action_type', 'change_price')->where('status', 'executed')->whereNull('undone_at')->whereBetween('executed_at', [now()->subYear(), now()->subDays(self::DAYS)])->latest('executed_at')->limit(30)->get(['id', 'payload', 'executed_at']);
        $products = Product::whereIn('id', $changes->pluck('payload.product_id'))->get(['id', 'store_id', 'external_id'])->keyBy('id');
        foreach ($changes as $c) {
            $p = $products[$c->payload['product_id']] ?? null;
            [$old, $new] = [(float) $c->payload['before'], (float) $c->payload['after']];
            if (! $p || isset($c->payload['variant']) || $old <= 0 || $new <= 0 || abs($new / $old - 1) < 0.03) {
                continue;
            }
            $at = $c->executed_at;
            $row = OrderItem::sold()->where('orders.store_id', $p->store_id)->whereBetween('placed_at', [$at->copy()->subDays(self::DAYS), $at->copy()->addDays(self::DAYS)])
                ->selectRaw('SUM(CASE WHEN product_ref = ? AND placed_at < ? THEN quantity ELSE 0 END) as before_one, SUM(CASE WHEN product_ref = ? AND placed_at >= ? THEN quantity ELSE 0 END) as after_one, SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END) as before_all, SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END) as after_all', [$p->external_id, $at, $p->external_id, $at, $at, $at])->toBase()->first();
            [$a, $b] = [(int) $row->before_one, (int) $row->after_one];
            [$rest, $later] = [$row->before_all - $a, $row->after_all - $b];
            if ($a < self::PIECES || $b < 1) {
                continue; // Nothing sold at all is more often an empty shelf than a price.
            }
            $trend = $rest >= 3 * self::PIECES && $later > 0 ? $later / $rest : 1;
            $found[] = max(-4, min(0, log($b / $a / $trend) / log($new / $old)));
        }
        sort($found);
        $n = count($found);

        return ['n' => $n, 'e' => $n ? round(($found[intdiv($n - 1, 2)] + $found[intdiv($n, 2)]) / 2, 2) : self::REACTION];
    }
}
