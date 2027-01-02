<?php

namespace App\Reports;

use App\Growth\Reviews;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\ReportUpload;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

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

    /** From which difference on something is told: normally, and when the owner wants to hear more. */
    private const FROM = ['ads' => [1.6, 1.3], 'drop' => [0.6, 0.75], 'returns' => [2.0, 1.5], 'visits' => [0.7, 0.85]];

    /** Fewer visitors than this in 30 days go up and down by chance. */
    private const VISITORS = 200;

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
        Problems::keep($items);
        foreach ($new as $i) {
            Audit::alert($i['text'], $i['good'] ? 'info' : 'error', $i['link']);
        }
    }

    /** What the last check found, unless it is old. */
    public static function last(Tenant $tenant): array
    {
        return ($tenant->unusual['day'] ?? '') >= now($tenant->timezone)->subDay()->toDateString() ? array_values(array_filter($tenant->unusual['items'], fn ($i) => ! in_array($i['key'], Problems::quiet(), true))) : [];
    }

    /** Without what somebody called “not a problem”. @return list<array{key: string, good: bool, size: string, text: string, link: string}> */
    public static function find(): array
    {
        $level = app(TenantContext::class)->tenant()->problem_level;
        $items = array_map(fn ($i) => $i + ['size' => 'high'], [...self::orders(), ...self::ads(), ...self::returns(), ...self::visits(), ...self::reports()]);
        $quiet = $items ? Problems::quiet() : [];

        return array_values(array_filter($items, fn ($i) => ! in_array($i['key'], $quiet, true) && ($level !== 'less' || $i['size'] === 'high')));
    }

    /** Whether a problem does not depend on fresh orders. */
    public static function separate(string $key): bool
    {
        return (bool) preg_match('/^(ads|returns|visits|report):?/', $key);
    }

    private static function from(string $what): float
    {
        return self::FROM[$what][app(TenantContext::class)->tenant()->problem_level === 'more' ? 1 : 0];
    }

    /** Products that come back much more often than in the three months before. */
    private static function returns(): array
    {
        [$month, $start] = [now()->subDays(30), now()->subDays(120)];
        $rows = ProductReturn::where('returned_on', '>=', $start->toDateString())->whereNotNull('product_ref')->groupBy('store_id', 'product_ref')
            ->selectRaw('store_id, product_ref, MAX(title) as title, SUM(CASE WHEN returned_on >= ? THEN quantity ELSE 0 END) as recent, SUM(CASE WHEN returned_on < ? THEN quantity ELSE 0 END) as earlier', [$month->toDateString(), $month->toDateString()])
            ->havingRaw('SUM(CASE WHEN returned_on >= ? THEN quantity ELSE 0 END) >= 4', [$month->toDateString()])->orderByDesc('recent')->limit(50)->toBase()->get();
        if ($rows->isEmpty()) {
            return [];
        }
        // Money given back does not mean that the piece was never sold.
        $sold = OrderItem::query()->join('orders', fn ($j) => $j->on('orders.id', '=', 'order_items.order_id')->on('orders.tenant_id', '=', 'order_items.tenant_id'))->whereNotIn('orders.status', array_diff(Order::LOST, ['refunded', 'fully refunded']))
            ->where('placed_at', '>=', $start)->whereIn('product_ref', $rows->pluck('product_ref')->unique())->groupBy('orders.store_id', 'product_ref')
            ->selectRaw('orders.store_id, product_ref, SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END) as recent, SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END) as earlier', [$month, $month])->toBase()->get()->keyBy(fn ($r) => "{$r->store_id}:{$r->product_ref}");
        $products = Product::whereIn('external_id', $rows->pluck('product_ref')->unique())->get(['id', 'store_id', 'external_id', 'title'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");
        $items = [];
        foreach ($rows as $r) {
            $s = $sold["{$r->store_id}:{$r->product_ref}"] ?? null;
            if (! $s || $s->recent < 10 || $s->earlier < 20) {
                continue;
            }
            [$rate, $usual] = [$r->recent / $s->recent, $r->earlier / $s->earlier];
            if ($rate < 0.08 || $rate < self::from('returns') * $usual) {
                continue;
            }
            $title = $products["{$r->store_id}:{$r->product_ref}"]->title ?? $r->title;
            $topic = ProductReturn::where('store_id', $r->store_id)->where('product_ref', $r->product_ref)->where('returned_on', '>=', $month->toDateString())->whereNotNull('reason')->pluck('reason')
                ->flatMap(fn ($reason) => array_slice(Reviews::topics(str_replace('_', ' ', $reason)), 0, 1))->countBy()->sortDesc()->keys()->first();
            $items[] = ['key' => mb_substr("returns:{$r->store_id}:{$r->product_ref}", 0, 150), 'good' => false, 'size' => $rate >= 2.5 * $usual ? 'high' : 'watch', 'link' => '/analytics/stock',
                'text' => '“'.mb_strimwidth($title, 0, 80, '…')."” comes back more often: {$r->recent} of {$s->recent} pieces in 30 days. Usual: ".round(100 * $usual).' of 100.'.($topic ? ' The reason named most: '.mb_strtolower(Reviews::TOPICS[$topic][0]).'.' : '')];
        }

        return array_slice($items, 0, 3);
    }

    /** Fewer visitors in the shop, as Google Analytics counts them. */
    private static function visits(): array
    {
        $f = ChannelAccount::where('provider', 'google')->where('status', 'connected')->whereNotNull('funnel')->orderByDesc('synced_at')->first(['funnel'])?->funnel;
        [$now, $before] = [$f['now']['session_start'] ?? null, $f['before']['session_start'] ?? 0];
        if ($now === null || $before < self::VISITORS || $now > self::from('visits') * $before) {
            return [];
        }

        return [['key' => 'visits', 'good' => false, 'size' => $now < 0.5 * $before ? 'high' : 'watch', 'link' => '/analytics', 'text' => 'Fewer visitors in your shop: '.number_format($now).' in 30 days. In the 30 days before: '.number_format($before).'.']];
    }

    /** Marketplaces whose order report is older than it usually gets. */
    private static function reports(): array
    {
        $items = [];
        $uploads = ReportUpload::where('kind', 'orders')->where('created_at', '>=', now()->subDays(365))->latest('created_at')->limit(300)->get(['store_id', 'created_at'])->groupBy('store_id');
        foreach ($uploads->isEmpty() ? [] : Store::whereIn('id', $uploads->keys())->where('status', 'connected')->where('mode', '!=', 'live')->get(['id', 'name', 'platform']) as $s) {
            $days = $uploads[$s->id]->map(fn ($u) => $u->created_at->toDateString())->unique()->values();
            if ($days->count() < 2) {
                continue; // One upload says nothing about how often somebody does it.
            }
            $usual = CarbonImmutable::parse($days->last())->diffInDays($days[0]) / ($days->count() - 1);
            $age = (int) CarbonImmutable::parse($days[0])->diffInDays(now());
            if ($age >= max(10, 1.5 * $usual) && $age <= 120) {
                $items[] = ['key' => "report:{$s->id}", 'good' => false, 'size' => 'watch', 'link' => "/connect/report/{$s->platform}", 'text' => "{$s->name} sent no orders for {$age} days. Upload a new report. Until then your figures miss these sales."];
            }
        }

        return $items;
    }

    /** Ads that suddenly cost much more than in the weeks before. @return list<array{key: string, good: bool, text: string, link: string}> */
    private static function ads(): array
    {
        $rows = CampaignMetric::ads()->filter(fn ($m) => isset($m->figures['week_spend'], $m->figures['spend']) && ! isset($m->figures['to'])); // An uploaded report does not know the last week.
        $usual = fn ($m) => max(0, $m->figures['spend'] - $m->figures['week_spend']) * 7 / 23; // Both are counted to today: 30 days and the last 7 of them.

        return $rows->groupBy(fn ($m) => $m->source.':'.($m->figures['currency'] ?? ''))->map(function ($g, $key) use ($usual) {
            [$week, $before, $all] = [$g->sum(fn ($m) => $m->figures['week_spend']), $g->sum($usual), $g->sum(fn ($m) => $m->figures['spend'])];
            if ($before <= 0 || $week < self::from('ads') * $before || $week - $before < 0.1 * $all) {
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
        } elseif ($usual >= self::ENOUGH && $now <= self::from('drop') * $usual && $now < min($sold)) {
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
