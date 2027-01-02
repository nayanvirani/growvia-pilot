<?php

namespace App\Reports;

use App\Growth\Suppliers;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SetPart;
use App\Models\Store;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * What the next 30 days may bring if nothing changes, always as a range. Counted from own orders without AI.
 * Every forecast is tried on past months first, so people see how wrong it can be.
 */
class Forecast
{
    public const DAYS = 30;

    /** Weeks of orders that are needed at least, and looked at most. */
    private const WEEKS = [8, 13];

    private const FEWEST_ORDERS = 20;

    /** Days that are read: enough to see the same season of last year. */
    private const HISTORY = 500;

    /** Past months that are guessed again. */
    private const TRIED = 3;

    /** Products with fewer pieces in 13 weeks get no forecast. */
    private const PIECES = 5;

    /** About 8 of 10 cases lie inside this many times the usual spread. */
    private const COVER = 1.28;

    /** Days until ordered pieces arrive, when the owner did not say. */
    public const LEAD = 21;

    /** The whole shop and each channel. "why" says what is missing when there is no forecast. */
    public static function shop(Tenant $tenant): array
    {
        [$currency, $series, $orders, $age, $left] = self::series();
        $none = fn (string $why) => ['why' => $why, 'currency' => $currency, 'likely' => null, 'low' => null, 'high' => null, 'left_out' => $left];
        $whole = self::together($series);
        if (intdiv(count($whole), 7) < self::WEEKS[0]) {
            return $none('A forecast needs at least '.self::WEEKS[0].' weeks of orders from your shop.');
        }
        if (array_sum($orders) < self::FEWEST_ORDERS) {
            return $none('There are too few orders for a forecast. It needs at least '.self::FEWEST_ORDERS.' in three months.');
        }
        $guess = self::guess($whole);
        $tried = self::tried($whole);
        $missed = count($tried) > 1 && 2 * count(array_filter($tried, fn ($t) => $t['inside'])) < count($tried);
        $names = Store::whereIn('id', array_keys($series))->pluck('name', 'id');
        $channels = [];
        foreach ($series as $id => $days) {
            $one = intdiv(count($days), 7) >= self::WEEKS[0] && $orders[$id] >= self::FEWEST_ORDERS / 2 ? self::guess($days) : null;
            $channels[] = ['id' => $id, 'name' => $names[$id] ?? 'Shop', 'old' => $age[$id]] + ($one ? self::nice($one) + ['trust' => self::trust($one, count($days), $age[$id], $missed)] : ['low' => null, 'likely' => null, 'high' => null, 'trust' => null]);
        }
        usort($channels, fn ($a, $b) => $b['likely'] <=> $a['likely']);
        $weeks = self::weeks($whole);

        return ['why' => null, 'currency' => $currency, 'left_out' => $left, 'weeks' => min(self::WEEKS[1], count($weeks)), 'orders' => array_sum($orders)] + self::nice($guess) + [
            'season' => $guess['season'], 'channels' => $channels, 'trust' => self::trust($guess, count($whole), max($age), $missed), 'missed' => $missed,
            'past' => array_map(fn ($w) => round($w), array_slice($weeks, -12)), 'ahead' => self::ahead($guess), 'months' => self::months($whole),
        ];
    }

    /** The last months, hidden and guessed again. @return array{tried: list<array>, off: ?int, inside: int, why: ?string, currency: string} */
    public static function exact(): array
    {
        [$currency, $series] = self::series();
        $whole = self::together($series);
        $tried = self::tried($whole);

        return ['currency' => $currency, 'tried' => array_reverse($tried), 'off' => $tried ? (int) round(array_sum(array_map(fn ($t) => abs($t['percent']), $tried)) / count($tried)) : null, 'inside' => count(array_filter($tried, fn ($t) => $t['inside'])),
            'why' => $tried ? null : 'This needs about '.(self::WEEKS[0] + 5).' weeks of orders. Then the last month can be hidden and guessed again.'];
    }

    /**
     * Pieces for each product, and how long the stock lasts. One product in several places counts once.
     *
     * @return array{items: list<array>, lead: int, stages: bool, more: int}
     */
    public static function products(Tenant $tenant, int $most = 60): array
    {
        $lead = $tenant->outlook['lead_days'] ?? Suppliers::days() ?? self::LEAD;
        $weeks = 2 * self::WEEKS[1];
        $end = CarbonImmutable::today('UTC');
        $from = $end->subDays(7 * $weeks);
        $first = Order::whereNotIn('status', Order::LOST)->groupBy('store_id')->selectRaw('store_id, MIN(placed_at) as first')->toBase()->pluck('first', 'store_id')->map(fn ($at) => intdiv((int) CarbonImmutable::parse($at, 'UTC')->diffInDays($end), 7));
        $week = 'CASE'.implode('', array_map(fn ($i) => " WHEN placed_at < ? THEN {$i}", range(0, $weeks - 1))).' END';
        $sold = OrderItem::sold()->where('placed_at', '>=', $from)->where('placed_at', '<', $end)->whereNotNull('product_ref')
            ->selectRaw("orders.tenant_id, orders.store_id, product_ref, quantity, {$week} as week", array_map(fn ($i) => $from->addDays(7 * ($i + 1)), range(0, $weeks - 1)));
        $rows = OrderItem::fromSub($sold, 'order_items')->groupBy('store_id', 'product_ref', 'week')->selectRaw('store_id, product_ref, week, SUM(quantity) as n')->toBase()->get()->groupBy(fn ($r) => "{$r->store_id}:{$r->product_ref}");
        $products = collect();
        foreach ($rows->map(fn ($g) => $g[0]->product_ref)->unique()->chunk(500) as $refs) {
            $products = $products->concat(Product::whereIn('external_id', $refs->values())->where('status', 'active')->get(['id', 'store_id', 'external_id', 'same_as']));
        }
        $sets = SetPart::join('products', 'products.id', '=', 'set_parts.part_id')->toBase()->get(['set_parts.product_id', 'set_parts.quantity', 'products.id', 'products.same_as'])->groupBy('product_id');
        $sum = [];
        foreach ($products as $p) {
            $known = min($weeks, $first[$p->store_id] ?? 0);
            foreach ($sets[$p->id] ?? [(object) ['id' => $p->id, 'same_as' => $p->same_as, 'quantity' => 1]] as $part) {
                $key = $part->same_as ?? $part->id;
                $sum[$key] ??= ['weeks' => array_fill(0, $weeks, 0), 'known' => 0];
                $sum[$key]['known'] = max($sum[$key]['known'], $known);
                foreach ($rows["{$p->store_id}:{$p->external_id}"] as $r) {
                    $sum[$key]['weeks'][$r->week] += $r->n * $part->quantity;
                }
            }
        }
        $sum = array_filter($sum, fn ($s) => $s['known'] >= self::WEEKS[0] && array_sum(array_slice($s['weeks'], -self::WEEKS[1])) >= self::PIECES);
        uasort($sum, fn ($a, $b) => array_sum(array_slice($b['weeks'], -self::WEEKS[1])) <=> array_sum(array_slice($a['weeks'], -self::WEEKS[1])));
        $shown = array_slice($sum, 0, $most, true);
        $keys = array_keys($shown);
        $places = Product::join('stores', 'stores.id', '=', 'products.store_id')->where('products.status', 'active')->where(fn ($q) => $q->whereIn('products.id', $keys)->orWhereIn('products.same_as', $keys))
            ->toBase()->get(['products.id', 'products.same_as', 'products.title', 'products.stock', 'products.price', 'products.currency', 'products.unit_cost', 'stores.mode'])->groupBy(fn ($p) => $p->same_as ?? $p->id);
        $today = CarbonImmutable::today($tenant->timezone);
        $items = [];
        foreach ($shown as $key => $s) {
            // The same choice as on the page about running out: the stock of the connected shop, or else the largest.
            $p = ($places[$key] ?? collect())->sortBy([fn ($a, $b) => ($a->stock === null ? 1 : 0) <=> ($b->stock === null ? 1 : 0), fn ($a, $b) => ($a->mode === 'live' ? 0 : 1) <=> ($b->mode === 'live' ? 0 : 1), fn ($a, $b) => $b->stock <=> $a->stock])->first();
            if ($p) {
                $items[] = self::product($p, $s, $lead, $today);
            }
        }

        return ['items' => $items, 'lead' => $lead, 'more' => count($sum) - count($shown), 'stages' => $first->max() >= $weeks];
    }

    private static function product(object $p, array $s, int $lead, CarbonImmutable $today): array
    {
        $recent = array_slice($s['weeks'], -min(self::WEEKS[1], $s['known']));
        $sold = array_find_key($s['weeks'], fn ($n) => $n > 0);
        // A product that is new has no weeks of zero before its first sale.
        $age = count($s['weeks']) - $sold;
        $new = $age < self::WEEKS[0] && $s['known'] >= count($s['weeks']);
        $g = self::range($new ? array_slice($recent, -max(2, $age)) : $recent, self::DAYS / 7, true);
        [$low, $high] = [(int) floor($g['low']), (int) ceil($g['high'])];
        $have = $p->stock === null ? null : max(0, $p->stock);
        $days = fn (float $pieces) => $pieces > 0 ? (int) floor($have * self::DAYS / $pieces) : null;
        $soon = $have === null ? null : $days($high);
        $before = array_sum(array_slice($s['weeks'], 0, self::WEEKS[1]));
        $now = array_sum(array_slice($s['weeks'], -self::WEEKS[1]));

        return ['id' => $p->id, 'title' => $p->title, 'stock' => $have, 'low' => $low, 'likely' => (int) round($g['likely']), 'high' => $high, 'soon' => $soon, 'late' => $have === null ? null : $days($low),
            'order_by' => $soon === null || $soon > $lead + self::DAYS ? null : $today->addDays(max(0, $soon - $lead))->toDateString(),
            // Enough until the next delivery after this one, for the likely speed.
            'order' => $have === null ? null : max(0, (int) ceil($g['likely'] * ($lead + self::DAYS) / self::DAYS) - $have),
            'price' => $p->price === null ? null : (float) $p->price, 'currency' => $p->currency, 'cost' => $p->unit_cost === null ? null : (float) $p->unit_cost,
            'stage' => match (true) {
                $new => 'new', $s['known'] < count($s['weeks']) || $before + $now < 2 * self::PIECES => null, $now >= 1.25 * $before => 'growing', $now <= 0.6 * $before => 'ending', default => 'steady'
            }];
    }

    /**
     * Sales per day and shop in the currency with the most orders. Each list ends with the last day that shop told us about,
     * so an old report does not look like a week without buyers.
     *
     * @return array{0: string, 1: array<int, list<float>>, 2: array<int, int>, 3: array<int, int>, 4: list<string>}
     */
    private static function series(): array
    {
        $today = CarbonImmutable::today('UTC');
        $rows = Order::whereNotIn('status', Order::LOST)->where('placed_at', '>=', $today->subDays(self::HISTORY))->where('placed_at', '<', $today)->groupByRaw('store_id, currency, DATE(placed_at)')
            ->selectRaw('store_id, currency, DATE(placed_at) as day, SUM(total) as total, COUNT(*) as n')->toBase()->get();
        if ($rows->isEmpty()) {
            return ['INR', [], [0], [0], []];
        }
        $currency = $rows->groupBy('currency')->sortByDesc(fn ($g) => $g->sum('n'))->keys()->first();
        $stores = Store::get(['id', 'name', 'mode', 'status', 'last_synced_at'])->keyBy('id');
        [$series, $orders, $age, $left] = [[], [], [], []];
        foreach ($rows->where('currency', $currency)->groupBy('store_id') as $id => $days) {
            $s = $stores[$id] ?? null;
            $last = CarbonImmutable::parse($days->max('day'), 'UTC');
            $told = $s?->mode === 'file' ? $last : ($s?->last_synced_at ? CarbonImmutable::parse($s->last_synced_at)->utc()->startOfDay()->subDay()->min($today->subDay()) : $last);
            $end = $told->max($last);
            $old = (int) $end->diffInDays($today->subDay());
            if ($old > 60) {
                $left[] = $s->name ?? 'A shop that is gone'; // Nothing for two months: it is over, or nobody sends its figures.

                continue;
            }
            $start = CarbonImmutable::parse($days->min('day'), 'UTC');
            $list = array_fill(0, (int) $start->diffInDays($end) + 1, 0.0);
            foreach ($days as $d) {
                $list[(int) $start->diffInDays(CarbonImmutable::parse($d->day, 'UTC'))] = (float) $d->total;
            }
            [$series[$id], $orders[$id], $age[$id]] = [$list, (int) $days->where('day', '>=', $end->subDays(91)->toDateString())->sum('n'), $old];
        }
        if ($others = $rows->where('currency', '!=', $currency)->pluck('currency')->unique()->all()) {
            $left[] = 'Orders in '.implode(', ', $others);
        }

        return [$currency, $series, $orders ?: [0], $age ?: [0], $left];
    }

    /** All shops in one list, counted back from the end of each. @return list<float> */
    private static function together(array $series): array
    {
        $length = $series ? max(array_map('count', $series)) : 0;
        $sum = array_fill(0, $length, 0.0);
        foreach ($series as $days) {
            $at = $length - count($days);
            foreach ($days as $i => $v) {
                $sum[$at + $i] += $v;
            }
        }

        return $sum;
    }

    /** Sums of 7 days, counted from the end. @return list<float> */
    private static function weeks(array $days): array
    {
        $rest = count($days) % 7;

        return array_map('array_sum', array_chunk(array_slice($days, $rest), 7));
    }

    private static function guess(array $days): array
    {
        $g = self::range(array_slice(self::weeks($days), -self::WEEKS[1]), self::DAYS / 7);
        $season = self::season($days);

        return ['season' => $season] + array_map(fn ($v) => $v * (1 + ($season ?? 0) / 100), $g);
    }

    /** The newest four weeks count double, because shops change. @return array{low: float, likely: float, high: float} */
    private static function range(array $weeks, float $length, bool $pieces = false): array
    {
        $n = count($weeks);
        $mean = array_sum($weeks) / $n;
        $likely = ($mean + array_sum(array_slice($weeks, -4)) / min(4, $n)) / 2 * $length;
        $spread = array_sum(array_map(fn ($w) => ($w - $mean) ** 2, $weeks)) / max(1, $n - 1);
        $spread = sqrt($pieces ? max($spread, $mean) : $spread); // Single pieces are never more regular than chance.
        // Chance within the month, and doubt about the average itself.
        $off = max(self::COVER * $spread * sqrt($length) * sqrt(1 + $length / $n), 0.05 * $likely); // No shop is more regular than this.

        return ['low' => max(0, $likely - $off), 'likely' => $likely, 'high' => $likely + $off];
    }

    /** How different the same 30 days of last year were from the 13 weeks before them, in percent. Only half of it is believed: one year is no rule. */
    private static function season(array $days): ?int
    {
        $n = count($days);
        $before = 7 * self::WEEKS[1];
        if ($n < 365 + $before) {
            return null;
        }
        $base = array_sum(array_slice($days, $n - 365 - $before, $before)) / $before;
        $then = array_sum(array_slice($days, $n - 365, self::DAYS)) / self::DAYS;

        return $base > 0 ? (int) round(50 * max(-0.8, min(1.5, $then / $base - 1))) : null;
    }

    /** The next four weeks, each wider than the one before. */
    private static function ahead(array $g): array
    {
        $part = 7 / self::DAYS;

        return array_map(function ($i) use ($g, $part) {
            $likely = $g['likely'] * $part;
            $off = ($g['high'] - $g['likely']) * sqrt($part) * (0.8 + 0.15 * $i);

            return ['low' => round(max(0, $likely - $off)), 'likely' => round($likely), 'high' => round($likely + $off)];
        }, [0, 1, 2, 3]);
    }

    /** Months that are clearly different from the usual one. Needs more than a year. @return ?list<array{month: int, percent: int}> */
    private static function months(array $days): ?array
    {
        if (count($days) < 425) {
            return null;
        }
        $end = CarbonImmutable::yesterday('UTC');
        $sums = $counts = [];
        foreach (array_slice($days, -425) as $i => $v) {
            $m = $end->subDays(424 - $i)->month;
            $sums[$m] = ($sums[$m] ?? 0) + $v;
            $counts[$m] = ($counts[$m] ?? 0) + 1;
        }
        $each = array_map(fn ($s, $n) => $s / $n, $sums, $counts);
        $usual = array_sum($each) / count($each);
        $list = [];
        foreach (array_keys($sums) as $i => $m) {
            $percent = $usual > 0 ? (int) round(100 * ($each[$i] / $usual - 1)) : 0;
            if (abs($percent) >= 15) {
                $list[] = ['month' => $m, 'percent' => $percent];
            }
        }
        usort($list, fn ($a, $b) => $a['month'] <=> $b['month']);

        return $list;
    }

    /** The last months, each guessed from the days before it only. */
    private static function tried(array $whole): array
    {
        $today = CarbonImmutable::today('UTC');
        $tried = [];
        for ($k = 1; $k <= self::TRIED; $k++) {
            $known = array_slice($whole, 0, max(0, count($whole) - $k * self::DAYS));
            if (intdiv(count($known), 7) < self::WEEKS[0]) {
                break;
            }
            $g = self::guess($known);
            $true = array_sum(array_slice($whole, count($known), self::DAYS));
            if ($g['likely'] > 0 && $true > 0) {
                $tried[] = ['from' => $today->subDays($k * self::DAYS)->toDateString(), 'to' => $today->subDays(($k - 1) * self::DAYS + 1)->toDateString(), 'true' => round($true), 'percent' => (int) round(100 * ($g['likely'] - $true) / $true), 'inside' => $true >= $g['low'] && $true <= $g['high']] + self::nice($g);
            }
        }

        return $tried;
    }

    /** @param bool $missed Most of the months we tried fell outside the range. */
    private static function trust(array $g, int $days, int $old, bool $missed): string
    {
        $wide = $g['likely'] > 0 ? ($g['high'] - $g['low']) / $g['likely'] : 9;

        return match (true) {
            $missed || $old > 7 || $wide > 1.2 => 'low', $wide > 0.6 || $days < 7 * self::WEEKS[1] => 'medium', default => 'high'
        };
    }

    /** Two figures that count. More would look exact. */
    private static function nice(array $g): array
    {
        $round = fn (float $v) => $v <= 0 ? 0 : round($v, 1 - (int) floor(log10($v)));

        return ['low' => $round($g['low']), 'likely' => $round($g['likely']), 'high' => $round($g['high'])];
    }
}
