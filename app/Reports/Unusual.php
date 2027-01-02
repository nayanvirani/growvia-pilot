<?php

namespace App\Reports;

use App\Models\CampaignMetric;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Support\Audit;

/**
 * Changes in the orders that stand out from the eight weeks before. Plain counting, no AI: it says what is
 * different and never why. Small numbers go up and down by chance, so they are left alone.
 */
class Unusual
{
    private const WEEKS = 8;

    /** Orders in a usual week from which on a change means something. */
    private const ENOUGH = 10;

    /** Days before the same thing is told again. */
    private const QUIET = 14;

    /** How many times the usual ad costs of a week are worth a warning. */
    private const SPIKE = 1.6;

    /** Once a day, in the morning of the workspace. */
    public static function daily(Tenant $tenant): void
    {
        $now = now($tenant->timezone);
        $old = $tenant->unusual ?? [];
        if ($now->hour < 9 || ($old['day'] ?? null) === $now->toDateString()) {
            return;
        }
        $items = self::find();
        $told = array_filter($old['told'] ?? [], fn ($day) => $day > $now->copy()->subDays(self::QUIET)->toDateString());
        $new = array_filter($items, fn ($i) => ! isset($told[$i['key']]));
        $tenant->update(['unusual' => ['day' => $now->toDateString(), 'items' => $items, 'told' => $told + array_fill_keys(array_column($new, 'key'), $now->toDateString())]]);
        foreach ($new as $i) {
            Audit::alert($i['text'], $i['good'] ? 'info' : 'error', $i['link']);
        }
    }

    /** What the last check found, unless it is old. */
    public static function last(Tenant $tenant): array
    {
        return ($tenant->unusual['day'] ?? '') >= now($tenant->timezone)->subDay()->toDateString() ? $tenant->unusual['items'] : [];
    }

    /** @return list<array{key: string, good: bool, text: string, link: string}> */
    public static function find(): array
    {
        return [...self::orders(), ...self::ads()];
    }

    /** Ads that suddenly cost much more than in the weeks before. @return list<array{key: string, good: bool, text: string, link: string}> */
    private static function ads(): array
    {
        $rows = CampaignMetric::ads()->filter(fn ($m) => isset($m->figures['week_spend'], $m->figures['spend']) && ! isset($m->figures['to'])); // An uploaded report does not know the last week.
        $usual = fn ($m) => max(0, $m->figures['spend'] - $m->figures['week_spend']) * 7 / 23; // Both are counted to today: 30 days and the last 7 of them.

        return $rows->groupBy(fn ($m) => $m->source.':'.($m->figures['currency'] ?? ''))->map(function ($g, $key) use ($usual) {
            [$week, $before, $all] = [$g->sum(fn ($m) => $m->figures['week_spend']), $g->sum($usual), $g->sum(fn ($m) => $m->figures['spend'])];
            if ($before <= 0 || $week < self::SPIKE * $before || $week - $before < 0.1 * $all) {
                return null;
            }
            $most = $g->sortByDesc(fn ($m) => $m->figures['week_spend'] - $usual($m))->first();
            $n = fn (float $v) => trim(($g[0]->figures['currency'] ?? '').' '.number_format($v));

            return ['key' => "ads:{$key}", 'good' => false, 'text' => CampaignMetric::from($g[0]->source)." ads cost much more than usual: {$n($week)} in 7 days. A usual week before had about {$n($before)}. “".mb_strimwidth($most->campaign_name, 0, 60, '…').'” rose most.', 'link' => '/campaigns/ads'];
        })->filter()->values()->all();
    }

    private static function orders(): array
    {
        $first = Order::min('placed_at');
        if ($first === null || $first > now()->subWeeks(self::WEEKS + 1)->toDateTimeString() || ! self::current()) {
            return [];
        }
        [$sold, $lost] = self::weeks();
        $now = array_shift($sold);
        $lostNow = array_shift($lost);
        $usual = (int) round(collect($sold)->median());
        $items = [];
        $add = function (string $key, bool $good, string $text, string $link = '/analytics') use (&$items) {
            $items[] = compact('key', 'good', 'text', 'link');
        };

        if ($usual * 2 / 7 >= 6 && Order::where('placed_at', '>=', now()->subDays(2))->doesntExist()) {
            $add('silent', false, 'No order for 2 days. Usually you get about '.round($usual / 7).' a day. Check that people can pay in your shop.');
        } elseif ($usual >= self::ENOUGH && $now <= 0.6 * $usual && $now < min($sold)) {
            $add('drop', false, "Fewer orders than usual: {$now} in 7 days. A usual week has about {$usual}.");
        } elseif ($usual >= self::ENOUGH && $now >= 1.6 * $usual && $now > max($sold)) {
            $add('jump', true, "More orders than usual: {$now} in 7 days. A usual week has about {$usual}. Check your stock.", '/products/restock');
        }

        $share = fn (int $bad, int $good) => $bad + $good ? $bad / ($bad + $good) : 0;
        if ($lostNow >= 5 && $share($lostNow, $now) >= max(0.1, 2.5 * $share(array_sum($lost), array_sum($sold)))) {
            $add('lost', false, "{$lostNow} orders of the last 7 days were cancelled, refunded or not paid. That is more than usual.");
        }
        // When everything stands still, a list of products would only repeat it.
        if (! array_intersect(['silent', 'drop'], array_column($items, 'key'))) {
            foreach (self::stopped() as $p) {
                $add("product:{$p['id']}", false, "“{$p['title']}” stopped selling: none in 7 days, usually about {$p['usual']} a week. Look at its page in your shop.", "/products/{$p['id']}");
            }
        }

        return $items;
    }

    /** Without fresh orders from every shop, a drop could just be a broken connection. */
    public static function current(): bool
    {
        $shops = Order::where('placed_at', '>=', now()->subWeeks(self::WEEKS + 1))->distinct()->pluck('store_id');

        return $shops->isNotEmpty() && SyncRun::where('resource', 'orders')->where('status', 'succeeded')->where('finished_at', '>=', now()->subDay())->whereIn('store_id', $shops)->distinct()->count('store_id') === $shops->count();
    }

    /** Orders per week, newest first: those that brought money, and those that did not. */
    private static function weeks(): array
    {
        $starts = array_map(fn ($i) => now()->subWeeks($i), range(1, self::WEEKS + 1));
        $case = 'CASE'.implode('', array_map(fn ($i) => " WHEN placed_at >= ? THEN {$i}", array_keys($starts))).' END';
        $bars = Order::where('placed_at', '>=', end($starts))->where('placed_at', '<=', now())->select(['tenant_id', 'status'])->selectRaw("{$case} as bar", $starts);
        $sold = $lost = array_fill(0, self::WEEKS + 1, 0);
        foreach (Order::fromSub($bars, 'orders')->groupBy('bar', 'status')->selectRaw('bar, status, COUNT(*) as n')->toBase()->get() as $r) {
            in_array($r->status, Order::LOST, true) ? $lost[$r->bar] += $r->n : $sold[$r->bar] += $r->n;
        }

        return [$sold, $lost];
    }

    /** Products in stock that sold every week and then not at all. */
    private static function stopped(): array
    {
        [$week, $weeks3] = [now()->subWeek(), now()->subWeeks(3)];
        $rows = OrderItem::sold()->where('placed_at', '>=', now()->subWeeks(self::WEEKS + 1))->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')
            ->selectRaw('orders.store_id, product_ref, SUM(quantity) as units, SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END) as recent', [$weeks3])
            ->havingRaw('SUM(quantity) >= ? AND SUM(CASE WHEN placed_at >= ? THEN 1 ELSE 0 END) = 0', [5 * self::WEEKS, $week])->orderByDesc('units')->limit(20)->toBase()->get()
            ->filter(fn ($r) => $r->recent >= 8); // Still sold well in the two weeks before.
        $products = Product::whereIn('external_id', $rows->pluck('product_ref'))->where('status', 'active')->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0))->get(['id', 'store_id', 'external_id', 'title'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");

        return $rows->map(fn ($r) => ($p = $products["{$r->store_id}:{$r->product_ref}"] ?? null) ? ['id' => $p->id, 'title' => mb_strimwidth($p->title, 0, 90, '…'), 'usual' => (int) round($r->units / self::WEEKS)] : null)->filter()->take(3)->values()->all();
    }
}
