<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;

/** Where the products could sell next. Points come from own orders and from what the owner found out. What nobody knows counts as weak. No AI, no legal advice. */
class Countries
{
    /** Points of each part. Together 100. */
    public const POINTS = ['orders' => 30, 'stays' => 30, 'delivery' => 20, 'papers' => 20];

    public const MONTHS = 6;

    /** Orders in this time that give all points. */
    private const MANY = 20;

    /** A share that gives all points for what stays. */
    private const GOOD = 35;

    /** Rules change. Older notes need a new look. */
    private const OLD = 180;

    public static function show(Tenant $tenant): array
    {
        $r = Prices::rules($tenant);
        $home = self::home($tenant);
        $from = now()->subMonths(self::MONTHS);
        $orders = Order::whereNotIn('status', Order::LOST)->whereNotNull('country')->where('placed_at', '>=', $from)->groupBy('country')->selectRaw('country, COUNT(*) as n')->toBase()->pluck('n', 'country');
        $home ??= $orders->sortDesc()->keys()->first();
        $notes = Country::all()->keyBy('code');
        $wanted = array_map(self::code(...), array_slice($tenant->profile['countries'] ?? [], 1));
        $codes = collect($notes->keys())->merge($orders->keys())->merge(array_filter($wanted))->unique()->reject(fn ($c) => $c === $home)->values();
        $products = self::products($tenant);
        $list = $codes->map(function ($code) use ($orders, $notes, $r, $products, $tenant) {
            $note = $notes[$code] ?? null;
            $n = (int) ($orders[$code] ?? 0);
            $fit = self::fit($products, $note, $r, $tenant);
            $best = $fit[0]['stays'] ?? null;
            $parts = [
                'orders' => min(1, $n / self::MANY), 'stays' => $best === null ? null : max(0, min(1, $best / self::GOOD)),
                'delivery' => $note?->days === null ? null : max(0, min(1, (21 - $note->days) / 16)), 'papers' => $note?->papers === null ? null : ['clear' => 1, 'open' => 0.4, 'hard' => 0][$note->papers],
            ];
            $points = array_map(fn ($k) => (int) round(self::POINTS[$k] * ($parts[$k] ?? 0.2)), array_combine(array_keys($parts), array_keys($parts)));

            return ['code' => $code, 'name' => AdStart::COUNTRIES[$code][0] ?? $code, 'orders' => $n, 'points' => $points, 'unknown' => array_keys(array_filter($parts, fn ($p) => $p === null)), 'score' => array_sum($points), 'note' => $note?->only(['delivery', 'days', 'duty', 'dearer', 'papers', 'note', 'source', 'looked_on']),
                'old' => $note?->looked_on?->lt(now()->subDays(self::OLD)) ?? false, 'products' => array_slice($fit, 0, 5), 'known' => isset(AdStart::COUNTRIES[$code])];
        })->sortByDesc('score')->values()->take(12)->all();

        return ['currency' => $r['currency'], 'home' => $home ? AdStart::COUNTRIES[$home][0] ?? $home : null, 'items' => $list, 'points' => self::POINTS, 'months' => self::MONTHS, 'all' => array_map(fn ($c) => $c[0], AdStart::COUNTRIES), 'fees' => $tenant->pricing !== null];
    }

    private static function home(Tenant $tenant): ?string
    {
        return self::code((string) ($tenant->profile['countries'][0] ?? ''));
    }

    private static function code(string $name): ?string
    {
        return isset(AdStart::COUNTRIES[strtoupper($name)]) ? strtoupper($name) : array_find_key(AdStart::COUNTRIES, fn ($c) => strcasecmp($c[0], $name) === 0);
    }

    /** The best sellers with a known cost, and how many pieces of them went to each country. */
    private static function products(Tenant $tenant): array
    {
        $rows = OrderItem::sold()->where('placed_at', '>=', now()->subMonths(self::MONTHS))->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref', 'orders.country')->selectRaw('orders.store_id, product_ref, orders.country as country, SUM(quantity) as n')->toBase()->get()->groupBy(fn ($r) => "{$r->store_id}:{$r->product_ref}")
            ->sortByDesc(fn ($g) => $g->sum('n'))->take(100);
        $products = Product::whereIn('external_id', $rows->map(fn ($g) => $g[0]->product_ref)->values())->where('status', 'active')->whereNotNull('unit_cost')->where('price', '>', 0)->where('currency', Prices::rules($tenant)['currency'])->get(['id', 'store_id', 'external_id', 'title', 'price', 'unit_cost'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");

        return $rows->map(fn ($g, $key) => isset($products[$key]) ? ['p' => $products[$key], 'all' => (int) $g->sum('n'), 'by' => $g->whereNotNull('country')->pluck('n', 'country')->all()] : null)->filter()->values()->all();
    }

    /** Which product fits this country: what stays there, and who already buys it. @return list<array> */
    private static function fit(array $products, ?Country $note, array $r, Tenant $tenant): array
    {
        if ($note?->delivery === null || $tenant->pricing === null) {
            return [];
        }
        $list = array_map(function ($x) use ($note, $r) {
            $price = round($x['p']->price * (1 + ($note->dearer ?? 0) / 100));
            $left = Prices::left($price, (float) $x['p']->unit_cost, ['shipping' => $note->delivery, 'tax' => 0] + $r) - $price * ($note->duty ?? 0) / 100;

            return ['id' => $x['p']->id, 'title' => $x['p']->title, 'price' => $price, 'left' => round($left), 'stays' => (int) round(100 * $left / $price), 'there' => (int) ($x['by'][$note->code] ?? 0), 'all' => $x['all']];
        }, $products);
        usort($list, fn ($a, $b) => [$b['left'] > 0, $b['there'], $b['stays']] <=> [$a['left'] > 0, $a['there'], $a['stays']]);

        return $list;
    }
}
