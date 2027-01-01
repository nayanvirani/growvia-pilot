<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Reports\Sales;
use Carbon\CarbonImmutable;

/**
 * What stays of the sales of the whole shop, what a change would mean, and what the next 30 days may bring.
 * Arithmetic only. None of this goes to an AI, and without every cost there is no profit figure.
 */
class Profit
{
    /** The same days that Meta and Google report. */
    public const DAYS = 30;

    /** Weeks of orders a forecast needs at least, and looks at most. */
    private const WEEKS = [8, 13];

    private const FEWEST_ORDERS = 20;

    public function month(Tenant $tenant): array
    {
        $rules = Prices::rules($tenant);
        $currency = $rules['currency'];
        $from = CarbonImmutable::now()->subDays(self::DAYS);
        $orders = fn () => Order::where('placed_at', '>=', $from)->whereNotIn('status', Order::LOST);
        $sales = round((float) $orders()->where('currency', $currency)->sum('total'), 2);
        $sold = OrderItem::sold()->where('placed_at', '>=', $from)->where('currency', $currency)->groupBy('orders.store_id', 'product_ref')
            ->selectRaw('orders.store_id, product_ref, MAX(order_items.title) as title, SUM(quantity) as units, SUM(order_items.total) as total')->toBase()->get();
        $products = collect();
        foreach ($sold->pluck('product_ref')->whereNotNull()->unique()->chunk(500) as $refs) {
            $products = $products->concat(Product::whereIn('external_id', $refs)->get(['id', 'store_id', 'external_id', 'title', 'price', 'currency', 'unit_cost']));
        }
        $products = $products->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");
        [$goods, $pieces, $missing, $weak] = [0.0, 0, [], []];
        // Nobody can enter a cost for what left the shop, so its sales do not count as earned either.
        [$gone, $sold] = $sold->partition(fn ($r) => ! isset($products["{$r->store_id}:{$r->product_ref}"]));
        $lost = round((float) $gone->sum('total'), 2);
        foreach ($sold as $row) {
            $p = $products["{$row->store_id}:{$row->product_ref}"];
            $pieces += $row->units;
            if ($p->unit_cost === null) {
                $missing[] = ['id' => $p->id, 'title' => $p->title, 'units' => (int) $row->units];

                continue;
            }
            $goods += $row->units * (float) $p->unit_cost;
            if ($check = Prices::check($p, $rules)) {
                $weak[] = ['id' => $p->id, 'title' => $p->title, 'units' => (int) $row->units, 'margin' => $check['margin'], 'left' => round($check['left'] * $row->units, 2)];
            }
        }
        usort($missing, fn ($a, $b) => $b['units'] <=> $a['units']);
        usort($weak, fn ($a, $b) => $a['margin'] <=> $b['margin']);
        $empty = $orders()->where('currency', $currency)->where('total', '>', 0)->whereNotExists(fn ($q) => $q->from('order_items')->whereColumn('order_items.order_id', 'orders.id')->whereColumn('order_items.tenant_id', 'orders.tenant_id'))->count();
        $other = $orders()->where('currency', '!=', $currency)->count();

        $ads = CampaignMetric::whereIn('source', ['meta_ads', 'google_ads'])->get(['figures']);
        $foreign = $ads->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0 && ($m->figures['currency'] ?? null) !== $currency)->isNotEmpty();
        $spend = round($ads->where(fn ($m) => ($m->figures['currency'] ?? null) === $currency)->sum(fn ($m) => $m->figures['spend'] ?? 0), 2);
        $broken = ChannelAccount::whereIn('provider', ['meta', 'google'])->where('status', '!=', 'connected')->where('status', '!=', 'disconnected')->exists();

        $set = $tenant->pricing !== null;
        $known = $sold->count() - count($missing);
        $checks = [
            ['key' => 'fees', 'name' => 'Fees and delivery', 'text' => $set ? 'The rates you entered' : 'Not entered yet', 'ok' => $set, 'link' => '/products/prices'],
            ['key' => 'goods', 'name' => 'Cost of products', 'text' => $sold->isEmpty() ? 'Nothing was sold' : "{$known} of {$sold->count()} sold products known", 'ok' => ! $missing, 'link' => '/products/prices?show=unknown'],
            ['key' => 'ads', 'name' => 'Ads', 'text' => match (true) {
                $foreign => "Your ad account uses another currency than {$currency}", $broken => 'An ad account must be connected again', $ads->isEmpty() => 'No ad figures. Ads count as 0', default => 'From Meta and Google',
            }, 'ok' => ! $foreign && ! $broken, 'link' => '/connect'],
        ];
        if ($empty) {
            $checks[] = ['key' => 'orders', 'name' => 'Orders', 'text' => $empty.($empty === 1 ? ' order does' : ' orders do').' not say what was bought', 'ok' => false, 'link' => '/connect'];
        }
        $kept = $sales - $lost;
        $tax = round($kept * $rules['tax'] / (100 + $rules['tax']), 2);
        $lines = [
            ['key' => 'sales', 'name' => 'Sales', 'amount' => $sales], ['key' => 'gone', 'name' => 'Products no longer in your list', 'amount' => -$lost], ['key' => 'tax', 'name' => 'Tax inside the prices', 'amount' => -$tax],
            ['key' => 'goods', 'name' => 'Cost of products', 'amount' => -round($goods, 2)], ['key' => 'delivery', 'name' => 'Delivery and packing', 'amount' => -round($pieces * $rules['shipping'], 2)],
            ['key' => 'fees', 'name' => 'Shop and payment fees', 'amount' => -round($kept * $rules['fee_percent'] / 100 + $pieces * $rules['fee_fixed'], 2)], ['key' => 'ads', 'name' => 'Ads', 'amount' => -$spend],
        ];
        $ready = $sales > 0 && ! array_any($checks, fn ($c) => ! $c['ok']);

        return [
            'currency' => $currency, 'days' => self::DAYS, 'from' => $from->toIso8601String(), 'pieces' => $pieces, 'sales' => $sales, 'ready' => $ready, 'checks' => $checks,
            'lines' => $ready ? array_values(array_filter($lines, fn ($l) => $l['key'] === 'sales' || $l['amount'] != 0)) : [], 'profit' => $ready ? round(array_sum(array_column($lines, 'amount')), 2) : null,
            'missing' => array_slice($missing, 0, 8), 'missing_count' => count($missing), 'gone' => $gone->pluck('title')->take(5)->values()->all(), 'weak' => array_slice($weak, 0, 5), 'other_orders' => $other, 'margin_goal' => $rules['margin'],
        ];
    }

    /** One product now and with another price, cost or number of pieces. */
    public function whatIf(Product $p, Tenant $tenant, ?float $price, ?float $cost, ?int $units): array
    {
        $r = Prices::rules($tenant);
        $sold = (int) OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays(self::DAYS))->sum('quantity');
        $now = ['price' => (float) $p->price, 'cost' => $p->unit_cost === null ? null : (float) $p->unit_cost, 'units' => $sold];
        $new = ['price' => $price ?? $now['price'], 'cost' => $cost ?? $now['cost'], 'units' => $units ?? $sold];
        $out = ['product' => $p->only(['id', 'title', 'currency']), 'ready' => $tenant->pricing !== null, 'same_currency' => $p->currency === $r['currency'], 'now' => $now, 'new' => $new];
        if (! $out['ready'] || ! $out['same_currency'] || $now['price'] <= 0 || $new['cost'] === null) {
            return $out + ['result' => null];
        }
        // Without a saved cost, the entered one counts for today as well.
        $now['cost'] ??= $new['cost'];
        $month = fn (array $x) => ['sales' => round($x['price'] * $x['units'], 2), 'tax' => round(($x['price'] - $x['price'] / (1 + $r['tax'] / 100)) * $x['units'], 2), 'goods' => round($x['cost'] * $x['units'], 2),
            'fees' => round(($x['price'] * $r['fee_percent'] / 100 + $r['fee_fixed'] + $r['shipping']) * $x['units'], 2), 'profit' => round(Prices::left($x['price'], $x['cost'], $r) * $x['units'], 2)];
        [$before, $after] = [$month($now), $month($new)];
        $left = Prices::left($new['price'], $new['cost'], $r);

        // How many pieces at the new price bring the profit of today.
        return ['now' => $now] + $out + ['result' => ['now' => $before, 'new' => $after, 'need' => $left > 0 && $before['profit'] > 0 ? (int) ceil(round($before['profit'] / $left, 6)) : null, 'loses' => $left <= 0]];
    }

    /** The next 30 days if nothing changes, as a range. Null figures come with the reason. */
    public function forecast(Tenant $tenant): array
    {
        $none = fn (string $why) => ['why' => $why, 'low' => null, 'likely' => null, 'high' => null];
        $first = Order::whereNotIn('status', Order::LOST)->min('placed_at');
        $weeks = $first ? min(self::WEEKS[1], (int) floor(CarbonImmutable::parse($first, 'UTC')->diffInDays(now()) / 7)) : 0;
        if ($weeks < self::WEEKS[0]) {
            return $none('A forecast needs at least '.self::WEEKS[0].' weeks of orders from your shop.');
        }
        $sales = Sales::period(91, $tenant->timezone)['currencies'][0] ?? null;
        if (! $sales || $sales['orders'] < self::FEWEST_ORDERS) {
            return $none('There are too few orders for a forecast. It needs at least '.self::FEWEST_ORDERS.' in three months.');
        }
        $points = array_slice($sales['points'], -$weeks);
        $mean = array_sum($points) / $weeks;
        $month = self::DAYS / 7;
        // The last four weeks count double, because shops change.
        $likely = ($mean + array_sum(array_slice($points, -4)) / 4) / 2 * $month;
        $spread = sqrt(array_sum(array_map(fn ($p) => ($p - $mean) ** 2, $points)) / ($weeks - 1));
        // Chance within the month, and doubt about the average itself. 1.28 covers about 8 of 10 cases.
        $off = 1.28 * $spread * sqrt($month) * sqrt(1 + $month / $weeks);
        $round = fn (float $v) => $v <= 0 ? 0 : round($v, 1 - (int) floor(log10($v)));

        return ['why' => null, 'currency' => $sales['currency'], 'weeks' => $weeks, 'orders' => $sales['orders'], 'low' => $round(max(0, $likely - $off)), 'likely' => $round($likely), 'high' => $round($likely + $off)];
    }
}
