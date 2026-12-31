<?php

namespace App\Reports;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Carbon\CarbonImmutable;
use DateTimeZone;

/** When, where and how people buy, from all orders together. Never about a single buyer. */
class Buyers
{
    public const DAYS = 180;

    /** Fewer orders than this say little about habits. */
    public const ENOUGH = 30;

    /** Countries with fewer orders are counted together, so nobody can be recognised. */
    private const GROUP = 5;

    /** How often two products must be sold together to be named. */
    private const TOGETHER = 3;

    /** Enough to see habits, and quick to count. */
    private const NEWEST = 5000;

    public static function overview(string $tz): array
    {
        $orders = Order::whereNotIn('status', Order::LOST)->whereNotNull('placed_at')->where('placed_at', '>=', now()->subDays(self::DAYS))
            ->latest('placed_at')->limit(self::NEWEST)->toBase()->get(['placed_at', 'total', 'currency', 'country']);
        $data = ['days' => self::DAYS, 'orders' => $orders->count(), 'needed' => self::ENOUGH];
        if ($data['orders'] < self::ENOUGH) {
            return $data;
        }
        $oldest = $orders->last()->placed_at;

        return $data + ['since' => CarbonImmutable::parse($oldest, 'UTC')->setTimezone($tz)->toDateString()]
            + self::times($orders, $tz) + ['countries' => self::countries($orders), 'value' => self::value($orders)] + self::baskets($oldest);
    }

    /** Orders per weekday, Monday first, and per quarter of the day, in the time zone of the workspace. */
    private static function times($orders, string $tz): array
    {
        $weekdays = array_fill(0, 7, 0);
        $parts = array_fill(0, 4, 0);
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone($tz);
        foreach ($orders as $o) {
            [$day, $hour] = explode(' ', (new \DateTimeImmutable($o->placed_at, $utc))->setTimezone($zone)->format('N G'));
            $weekdays[$day - 1]++;
            $parts[intdiv((int) $hour, 6)]++;
        }

        return ['weekdays' => $weekdays, 'parts' => $parts, 'best_day' => self::peak($weekdays), 'best_part' => self::peak($parts)];
    }

    /** The highest place, but only when it clearly stands out from an even spread. */
    private static function peak(array $counts): ?int
    {
        $top = max($counts);

        return $top >= 1.25 * array_sum($counts) / count($counts) ? array_search($top, $counts, true) : null;
    }

    /** @return array{known: int, list: list<array{code: string, orders: int}>, other: int} */
    private static function countries($orders): array
    {
        $counts = $orders->whereNotNull('country')->countBy('country')->sortDesc();
        $shown = $counts->filter(fn ($n) => $n >= self::GROUP)->take(8);

        return ['known' => $counts->sum(), 'list' => $shown->map(fn ($n, $code) => ['code' => (string) $code, 'orders' => $n])->values()->all(), 'other' => $counts->sum() - $shown->sum()];
    }

    /** The order in the middle, because one very large order would pull an average up. */
    private static function value($orders): array
    {
        $group = $orders->groupBy('currency')->sortByDesc->count()->first();

        return ['currency' => $group[0]->currency, 'middle' => round((float) $group->median('total'), 2)];
    }

    /** What is bought in one order. */
    private static function baskets(string $from): array
    {
        $lines = OrderItem::sold()->where('placed_at', '>=', $from)->orderBy('order_items.order_id')->toBase()->select(['order_items.order_id', 'orders.store_id', 'product_ref', 'order_items.quantity'])->cursor();
        $with = $several = 0;
        $pairs = $refs = [];
        $pieces = 0;
        $close = function () use (&$refs, &$pieces, &$with, &$several, &$pairs) {
            if (! $pieces) {
                return;
            }
            $with++;
            $several += $pieces > 1 ? 1 : 0;
            $list = array_keys($refs);
            if (count($list) > 1 && count($list) <= 10) { // A wholesale order says nothing about what fits together.
                sort($list, SORT_STRING);
                foreach ($list as $i => $a) {
                    foreach (array_slice($list, $i + 1) as $b) {
                        $pairs["{$a}\n{$b}"] = ($pairs["{$a}\n{$b}"] ?? 0) + 1;
                    }
                }
            }
        };
        $current = null;
        foreach ($lines as $l) {
            if ($l->order_id !== $current) {
                $close();
                [$current, $refs, $pieces] = [$l->order_id, [], 0];
            }
            $pieces += (int) $l->quantity;
            if ($l->product_ref !== null) {
                $refs["{$l->store_id}:{$l->product_ref}"] = true;
            }
        }
        $close();

        return ['with_lines' => $with, 'several' => $several, 'pairs' => self::named($pairs)];
    }

    /** The most frequent pairs of products that are still in the shop. */
    private static function named(array $pairs): array
    {
        $pairs = array_filter($pairs, fn ($n) => $n >= self::TOGETHER);
        arsort($pairs);
        $pairs = array_slice($pairs, 0, 30, true);
        $split = array_map(fn ($key) => explode("\n", $key), array_keys($pairs));
        $refs = array_map(fn ($key) => explode(':', $key, 2)[1], array_unique(array_merge(...$split ?: [[]])));
        $products = Product::whereIn('external_id', $refs)->get(['id', 'store_id', 'external_id', 'title'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");
        $rows = [];
        foreach (array_combine(array_keys($pairs), $split) as $key => [$a, $b]) {
            if (isset($products[$a], $products[$b])) {
                $rows[] = ['a' => $products[$a]->only(['id', 'title']), 'b' => $products[$b]->only(['id', 'title']), 'orders' => $pairs[$key]];
            }
        }

        return array_slice($rows, 0, 8);
    }
}
