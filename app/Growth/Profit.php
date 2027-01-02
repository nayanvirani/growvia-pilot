<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Store;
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
        $places = $this->places($from, $rules);
        $sum = fn (string $key) => array_sum(array_column($places, $key));
        [$sales, $lost, $goods, $pieces] = [round($sum('sales'), 2), round($sum('lost'), 2), $sum('goods'), $sum('pieces')];
        [$missing, $weak, $gone] = [array_merge(...array_column($places, 'missing')), array_merge(...array_column($places, 'weak')), collect(array_merge(...array_column($places, 'gone')))];
        usort($missing, fn ($a, $b) => $b['units'] <=> $a['units']);
        usort($weak, fn ($a, $b) => $a['margin'] <=> $b['margin']);
        [$empty, $different] = [$sum('empty'), $sum('different')];
        $other = Order::where('placed_at', '>=', $from)->whereNotIn('status', Order::LOST)->where('currency', '!=', $currency)->count();

        $ads = CampaignMetric::ads();
        $foreign = $ads->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0 && ($m->figures['currency'] ?? null) !== $currency)->isNotEmpty();
        $spend = round($ads->where(fn ($m) => ($m->figures['currency'] ?? null) === $currency)->sum(fn ($m) => $m->figures['spend'] ?? 0), 2);
        $broken = ChannelAccount::whereIn('provider', ['meta', 'google', 'amazonads'])->where('status', '!=', 'connected')->where('status', '!=', 'disconnected')->exists();

        $set = $tenant->pricing !== null;
        $known = $different - count($missing);
        $checks = [
            ['key' => 'fees', 'name' => 'Fees and delivery', 'text' => $set ? 'The rates you entered' : 'Not entered yet', 'ok' => $set, 'link' => '/products/prices'],
            ['key' => 'goods', 'name' => 'Cost of products', 'text' => ! $different ? 'Nothing was sold' : "{$known} of {$different} sold products known", 'ok' => ! $missing, 'link' => '/products/prices?show=unknown'],
            ['key' => 'ads', 'name' => 'Ads', 'text' => match (true) {
                $foreign => "Your ad account uses another currency than {$currency}", $broken => 'An ad account must be connected again', $ads->isEmpty() => 'No ad figures. Ads count as 0', default => 'From '.$ads->pluck('source')->unique()->map(CampaignMetric::from(...))->join(', ', ' and '),
            }, 'ok' => ! $foreign && ! $broken, 'link' => '/connect'],
        ];
        if ($empty) {
            $checks[] = ['key' => 'orders', 'name' => 'Orders', 'text' => $empty.($empty === 1 ? ' order does' : ' orders do').' not say what was bought', 'ok' => false, 'link' => '/connect'];
        }
        $lines = [
            ['key' => 'sales', 'name' => 'Sales', 'amount' => $sales], ['key' => 'gone', 'name' => 'Products no longer in your list', 'amount' => -$lost], ['key' => 'returned', 'name' => 'Money given back', 'amount' => -round($sum('returned'), 2)], ['key' => 'tax', 'name' => 'Tax inside the prices', 'amount' => -round($sum('tax'), 2)],
            ['key' => 'goods', 'name' => 'Cost of products', 'amount' => -round($goods, 2)], ['key' => 'delivery', 'name' => 'Delivery and packing', 'amount' => -round($sum('delivery'), 2)],
            ['key' => 'fees', 'name' => 'Shop and payment fees', 'amount' => -round($sum('fees'), 2)], ['key' => 'ads', 'name' => 'Ads', 'amount' => -$spend],
        ];
        $ready = $sales > 0 && ! array_any($checks, fn ($c) => ! $c['ok']);

        return [
            'currency' => $currency, 'days' => self::DAYS, 'from' => $from->toIso8601String(), 'pieces' => $pieces, 'sales' => $sales, 'ready' => $ready, 'checks' => $checks,
            'lines' => $ready ? array_values(array_filter($lines, fn ($l) => $l['key'] === 'sales' || $l['amount'] != 0)) : [], 'profit' => $ready ? round(array_sum(array_column($lines, 'amount')), 2) : null,
            'missing' => array_slice($missing, 0, 8), 'missing_count' => count($missing), 'gone' => $gone->take(5)->all(), 'weak' => array_slice($weak, 0, 5), 'other_orders' => $other, 'margin_goal' => $rules['margin'],
        ];
    }

    /** What stays on each channel, before ads: nobody can say which ad brought an order on a marketplace. */
    public function channels(Tenant $tenant): array
    {
        $rules = Prices::rules($tenant);
        $from = CarbonImmutable::now()->subDays(self::DAYS);
        $stores = Store::get(['id', 'name', 'mode', 'last_synced_at'])->keyBy('id');
        $list = [];
        foreach ($this->places($from, $rules) as $id => $p) {
            $ready = $tenant->pricing !== null && ! $p['missing'] && ! $p['empty'];
            $net = $p['sales'] - $p['lost'] - $p['returned'] - $p['tax'] - $p['goods'] - $p['delivery'] - $p['fees'];
            $money = array_map(fn ($v) => round($v, 2), array_intersect_key($p, array_flip(['sales', 'lost', 'returned', 'tax', 'goods', 'delivery', 'fees'])));
            $list[] = ['id' => $id, 'name' => $stores[$id]->name, 'file' => $stores[$id]->mode === 'file', 'as_of' => $stores[$id]->last_synced_at, 'orders' => $p['orders'], 'real_fees' => $p['real_fees'], 'missing' => count($p['missing']), 'empty' => $p['empty'],
                'profit' => $ready ? round($net, 2) : null, 'share' => $ready && $p['sales'] > 0 ? round(100 * $net / $p['sales'], 1) : null] + $money;
        }
        usort($list, fn ($a, $b) => [$b['profit'] !== null, $b['profit'] ?? $b['sales']] <=> [$a['profit'] !== null, $a['profit'] ?? $a['sales']]);

        return ['currency' => $rules['currency'], 'days' => self::DAYS, 'ready' => $tenant->pricing !== null, 'channels' => $list];
    }

    /** @return array<int, array> By shop or marketplace. Real fees of a report count more than the rates the owner entered. */
    private function places(CarbonImmutable $from, array $rules): array
    {
        $currency = $rules['currency'];
        $lost = "'".implode("', '", Order::LOST)."'";
        $kept = fn (string $what) => "SUM(CASE WHEN status NOT IN ({$lost}) THEN {$what} ELSE 0 END)";
        $orders = Order::where('placed_at', '>=', $from)->where('currency', $currency)->groupBy('store_id')
            ->selectRaw("store_id, {$kept('total')} as sales, {$kept('1')} as orders, {$kept('CASE WHEN fee IS NULL THEN total ELSE 0 END')} as guessed, SUM(fee) as fee, SUM(delivery) as delivery, COUNT(fee) as real_fees")->toBase()->get()->keyBy('store_id');
        $empty = Order::where('placed_at', '>=', $from)->whereNotIn('status', Order::LOST)->where('currency', $currency)->where('total', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('order_items')->whereColumn('order_items.order_id', 'orders.id')->whereColumn('order_items.tenant_id', 'orders.tenant_id'))->groupBy('store_id')->selectRaw('store_id, COUNT(*) as n')->toBase()->pluck('n', 'store_id');
        $returned = ProductReturn::where('returned_on', '>=', $from->toDateString())->whereIn('store_id', Store::where('currency', $currency)->select('id'))->groupBy('store_id')->selectRaw('store_id, SUM(amount) as total')->toBase()->pluck('total', 'store_id');
        $sold = OrderItem::sold()->where('placed_at', '>=', $from)->where('currency', $currency)->groupBy('orders.store_id', 'product_ref')
            ->selectRaw('orders.store_id, product_ref, MAX(order_items.title) as title, SUM(quantity) as units, SUM(order_items.total) as total')
            ->selectRaw('SUM(CASE WHEN orders.fee IS NULL THEN quantity ELSE 0 END) as fee_units, SUM(CASE WHEN orders.delivery IS NULL THEN quantity ELSE 0 END) as ship_units, SUM(CASE WHEN orders.fee IS NULL THEN order_items.total ELSE 0 END) as fee_total')->toBase()->get();
        $products = collect();
        foreach ($sold->pluck('product_ref')->whereNotNull()->unique()->chunk(500) as $refs) {
            $products = $products->concat(Product::whereIn('external_id', $refs)->get(['id', 'store_id', 'external_id', 'title', 'price', 'currency', 'unit_cost']));
        }
        $products = $products->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");
        $bySold = $sold->groupBy('store_id');
        $list = [];
        foreach ($orders as $id => $o) {
            $x = ['sales' => (float) $o->sales, 'orders' => (int) $o->orders, 'real_fees' => $o->real_fees > 0, 'empty' => (int) ($empty[$id] ?? 0), 'returned' => (float) ($returned[$id] ?? 0), 'lost' => 0.0, 'goods' => 0.0, 'pieces' => 0, 'different' => 0, 'missing' => [], 'weak' => [], 'gone' => []];
            [$feeUnits, $shipUnits, $guessed] = [0, 0, (float) $o->guessed];
            foreach ($bySold[$id] ?? [] as $row) {
                $p = $products["{$id}:{$row->product_ref}"] ?? null;
                if (! $p) {
                    // Nobody can enter a cost for what left the shop, so its sales do not count as earned either.
                    $x['lost'] += (float) $row->total;
                    $guessed -= (float) $row->fee_total;
                    $x['gone'][] = $row->title;

                    continue;
                }
                $x['different']++;
                $x['pieces'] += $row->units;
                $feeUnits += $row->fee_units;
                $shipUnits += $row->ship_units;
                if ($p->unit_cost === null) {
                    $x['missing'][] = ['id' => $p->id, 'title' => $p->title, 'units' => (int) $row->units];

                    continue;
                }
                $x['goods'] += $row->units * (float) $p->unit_cost;
                if ($check = Prices::check($p, $rules)) {
                    $x['weak'][] = ['id' => $p->id, 'title' => $p->title, 'units' => (int) $row->units, 'margin' => $check['margin'], 'left' => round($check['left'] * $row->units, 2)];
                }
            }
            $x['tax'] = ($x['sales'] - $x['lost'] - $x['returned']) * $rules['tax'] / (100 + $rules['tax']);
            $x['delivery'] = (float) $o->delivery + $shipUnits * $rules['shipping'];
            $x['fees'] = (float) $o->fee + $guessed * $rules['fee_percent'] / 100 + $feeUnits * $rules['fee_fixed'];
            $list[$id] = $x;
        }

        return $list;
    }

    /** One product now and with another price, discount, cost, number of pieces, ad money or stock. */
    public function whatIf(Product $p, Tenant $tenant, ?float $price, ?float $cost, ?int $units, float $discount = 0, float $ads = 0, ?int $stock = null): array
    {
        $r = Prices::rules($tenant);
        $sold = (int) OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays(self::DAYS))->sum('quantity');
        $now = ['price' => (float) $p->price, 'cost' => $p->unit_cost === null ? null : (float) $p->unit_cost, 'units' => $sold];
        $stock ??= $p->stock === null ? null : max(0, $p->stock);
        $full = $price ?? $now['price'];
        $new = ['full' => $full, 'discount' => $discount, 'ads' => $ads, 'stock' => $stock, 'price' => round($full * (1 - $discount / 100), 2), 'cost' => $cost ?? $now['cost'], 'units' => $units ?? $sold];
        $out = ['product' => $p->only(['id', 'title', 'currency']), 'ready' => $tenant->pricing !== null, 'same_currency' => $p->currency === $r['currency'], 'now' => $now, 'new' => $new];
        if (! $out['ready'] || ! $out['same_currency'] || $now['price'] <= 0 || $new['cost'] === null) {
            return $out + ['result' => null];
        }
        // Without a saved cost, the entered one counts for today as well.
        $now['cost'] ??= $new['cost'];
        $month = fn (array $x) => ['sales' => round($x['price'] * $x['units'], 2), 'tax' => round(($x['price'] - $x['price'] / (1 + $r['tax'] / 100)) * $x['units'], 2), 'goods' => round($x['cost'] * $x['units'], 2),
            'fees' => round(($x['price'] * $r['fee_percent'] / 100 + $r['fee_fixed'] + $r['shipping']) * $x['units'], 2), 'profit' => round(Prices::left($x['price'], $x['cost'], $r) * $x['units'], 2)];
        [$before, $after] = [$month($now), $month($new)];
        // What is spent on ads today is not known for one product, so this counts as new money.
        $after = ['ads' => round($ads, 2), 'profit' => round($after['profit'] - $ads, 2)] + $after;
        $before['ads'] = 0;
        $left = Prices::left($new['price'], $new['cost'], $r);

        // How many pieces at the new price bring the profit of today.
        return ['now' => $now] + $out + ['result' => ['now' => $before, 'new' => $after, 'need' => $left > 0 && $before['profit'] + $ads > 0 ? (int) ceil(round((max(0, $before['profit']) + $ads) / $left, 6)) : null, 'loses' => $left <= 0,
            // How long the stock lasts at this speed, and the money that is still on the shelf after a month.
            'stock' => $stock === null ? null : ['days' => $new['units'] > 0 ? (int) floor($stock / $new['units'] * self::DAYS) : null, 'missing' => max(0, $new['units'] - $stock), 'left' => max(0, $stock - $new['units']), 'tied' => round(max(0, $stock - $new['units']) * $new['cost'], 2)]]];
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
