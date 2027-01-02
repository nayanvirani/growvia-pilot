<?php

namespace App\Reports;

use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\Competitor;
use App\Models\CompetitorChange;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReportUpload;
use App\Models\Store;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Why sales went up or down: where the difference is, what fits to it, and what nobody can know. Counted, no AI.
 * “High” trust means measured. Two things that only happened in the same weeks are never called a cause.
 */
class Why
{
    /** A product counts here from this share of the whole difference on. */
    private const PART = 0.05;

    private const MOST = 6;

    /** @return ?array Null while there are not enough orders to compare two times */
    public static function show(Tenant $tenant, int $days): ?array
    {
        $first = Order::min('placed_at');
        $now = CarbonImmutable::now();
        $start = CarbonImmutable::now($tenant->timezone)->startOfDay()->addDay()->subDays($days)->utc();
        $times = [$start->subDays($days), $now->subDays($days), $start, $now];
        if ($first === null || CarbonImmutable::parse($first, 'UTC')->gt($times[0])) {
            return null;
        }
        $shops = self::sums(Order::whereNotIn('status', Order::LOST), 'orders.store_id', 'total', $times);
        if ($shops->isEmpty()) {
            return null;
        }
        $currency = $shops->groupBy('currency')->sortByDesc(fn ($g) => $g->sum('orders'))->keys()->first();
        $shops = $shops->where('currency', $currency);
        [$total, $before] = [round($shops->sum('now_sum'), 2), round($shops->sum('old_sum'), 2)];
        $names = Store::pluck('name', 'id');
        $change = round($total - $before, 2);
        $products = self::products($times, $currency);
        $reasons = $change < 0 ? self::reasons($products, abs($change), $days, $times, $tenant, $currency) : self::gains($products, $change);

        return [
            'days' => $days, 'currency' => $currency, 'total' => $total, 'before' => $before, 'change' => $change,
            'channels' => $shops->map(fn ($s) => ['name' => $names[$s->store_id] ?? 'Shop', 'before' => round((float) $s->old_sum, 2), 'now' => round((float) $s->now_sum, 2)])->sortByDesc('before')->values()->all(),
            'reasons' => $reasons, 'unknown' => self::unknown($times[2]),
            'explained' => $change < 0 ? round(min(1, array_sum(array_map(fn ($r) => $r['trust'] === 'high' ? $r['amount'] ?? 0 : 0, $reasons)) / abs($change)), 2) : null,
        ];
    }

    /** The sentence for the first page. */
    public static function short(Tenant $tenant): ?array
    {
        $w = self::show($tenant, 30);
        if (! $w || ! $w['before']) {
            return null;
        }
        $percent = (int) round(100 * $w['change'] / $w['before']);
        $top = $w['reasons'][0] ?? null;

        return ['percent' => $percent, 'currency' => $w['currency'], 'total' => $w['total'], 'change' => $w['change'], 'reason' => abs($percent) >= 5 ? $top['title'] ?? null : null, 'link' => $top['link'] ?? null, 'action' => $top['action'] ?? null];
    }

    private static function sums($q, string $by, string $sum, array $t): Collection
    {
        [$a, $b, $c, $d] = $t;

        return $q->where('placed_at', '>=', $a)->where('placed_at', '<=', $d)->where(fn ($w) => $w->where('placed_at', '<=', $b)->orWhere('placed_at', '>=', $c))->groupByRaw("{$by}, currency")
            ->selectRaw("{$by}, currency, COUNT(*) as orders, SUM(CASE WHEN placed_at >= ? THEN {$sum} ELSE 0 END) as now_sum, SUM(CASE WHEN placed_at < ? THEN {$sum} ELSE 0 END) as old_sum", [$c, $c])->toBase()->get();
    }

    /** Sold lines per product in both times, with what we know about the product today. */
    private static function products(array $t, string $currency): Collection
    {
        [$a, $b, $c, $d] = $t;
        $rows = OrderItem::sold()->where('currency', $currency)->where('placed_at', '>=', $a)->where('placed_at', '<=', $d)->where(fn ($w) => $w->where('placed_at', '<=', $b)->orWhere('placed_at', '>=', $c))->whereNotNull('product_ref')
            ->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, MAX(order_items.title) as title, SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END) as now_n, SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END) as old_n, '
                .'SUM(CASE WHEN placed_at >= ? THEN order_items.total ELSE 0 END) as now_sum, SUM(CASE WHEN placed_at < ? THEN order_items.total ELSE 0 END) as old_sum', [$c, $c, $c, $c])->toBase()->get();
        $known = collect();
        foreach ($rows->pluck('product_ref')->unique()->chunk(500) as $refs) {
            $known = $known->concat(Product::whereIn('external_id', $refs)->get(['id', 'store_id', 'external_id', 'title', 'status', 'stock']));
        }
        $known = $known->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");

        return $rows->map(fn ($r) => (object) ['product' => $p = $known["{$r->store_id}:{$r->product_ref}"] ?? null, 'title' => mb_strimwidth($p->title ?? $r->title, 0, 90, '…'), 'now_n' => (int) $r->now_n, 'old_n' => (int) $r->old_n, 'change' => round($r->now_sum - $r->old_sum, 2)]);
    }

    /** @return list<array{title: string, text: string, trust: string, amount: ?float, link: ?string, action: ?string}> */
    private static function reasons(Collection $products, float $missing, int $days, array $t, Tenant $tenant, string $currency): array
    {
        $down = $products->filter(fn ($p) => -$p->change >= self::PART * $missing && $p->old_n - $p->now_n >= 2)->sortBy('change')->take(self::MOST);
        $ids = $down->map(fn ($p) => $p->product?->id)->filter()->values();
        $done = Approval::whereIn('action_type', ['change_price', 'publish_product'])->where('status', 'executed')->whereNull('undone_at')->where('executed_at', '>=', $t[0])->latest('executed_at')->limit(500)->get(['id', 'action_type', 'payload', 'executed_at'])->filter(fn ($a) => $ids->contains($a->payload['product_id'] ?? null))
            ->groupBy(fn ($a) => $a->payload['product_id']);
        $reasons = [];
        foreach ($down as $p) {
            $pieces = "{$p->now_n} pieces sold in {$days} days, {$p->old_n} before.";
            $link = $p->product ? "/products/{$p->product->id}" : null;
            $mine = $done[$p->product->id ?? 0] ?? collect();
            $price = $mine->first(fn ($a) => $a->action_type === 'change_price' && (float) ($a->payload['after'] ?? 0) > (float) ($a->payload['before'] ?? INF));
            $text = $mine->firstWhere('action_type', 'publish_product');
            [$title, $more, $trust, $link, $action] = match (true) {
                $p->product && $p->product->status !== 'active' => ["“{$p->title}” is not for sale any more", 'It is switched off in your shop.', 'high', $link, 'Look at it'],
                $p->product && $p->product->stock !== null && $p->product->stock <= 0 => ["“{$p->title}” is sold out", 'Your shop reports 0 pieces in stock.', 'high', '/products/restock', 'Order more'],
                $price !== null => ["“{$p->title}” costs more now", 'The price went up on '.$price->executed_at->format('j M').'. Fewer people bought after that.', 'medium', $link, 'Look at it'],
                $text !== null => ["“{$p->title}” sells less with its new text", 'The listing was changed on '.$text->executed_at->format('j M').'. That can be the reason, or chance.', 'low', $link, 'Look at it'],
                default => ["“{$p->title}” sells less", 'We found no reason in your figures.', 'low', $link, $link ? 'Look at it' : null],
            };
            $reasons[] = ['title' => $title, 'text' => "{$pieces} {$more}", 'trust' => $trust, 'amount' => -$p->change, 'link' => $link, 'action' => $action];
        }
        $funnel = Funnel::show();
        $visits = $days === 30 ? self::visits() : null;
        if ($visits && $visits[0] < 0.9 * $visits[1]) {
            $reasons[] = ['title' => 'Fewer people visited your shop', 'text' => number_format($visits[0]).' visitors in 30 days, '.number_format($visits[1]).' before. Counted by Google Analytics.', 'trust' => 'medium', 'amount' => null, 'link' => '/analytics', 'action' => 'See the visitors'];
        } elseif ($days === 30 && $funnel && $funnel['fell']) {
            $s = collect($funnel['steps'])->firstWhere('key', $funnel['fell']);
            $reasons[] = ['title' => 'Visitors stop at one step: '.lcfirst($s['name']), 'text' => "{$s['share']} of 100 go on there now, {$s['share_before']} before. Counted by Google Analytics.", 'trust' => 'medium', 'amount' => null, 'link' => '/analytics', 'action' => 'See the steps'];
        }
        if ($season = self::season($t, $currency)) {
            $reasons[] = ['title' => 'Sales also fell at this time last year', 'text' => "By {$season}% from one {$days}-day time to the next. It can be the season.", 'trust' => 'medium', 'amount' => null, 'link' => null, 'action' => null];
        }
        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($reasons, fn ($a, $b) => [$rank[$a['trust']], -($a['amount'] ?? 0)] <=> [$rank[$b['trust']], -($b['amount'] ?? 0)]);

        return $reasons;
    }

    private static function gains(Collection $products, float $more): array
    {
        return $products->filter(fn ($p) => $p->change > 0 && $p->change >= self::PART * $more && $p->now_n - $p->old_n >= 2)->sortByDesc('change')->take(self::MOST)
            ->map(fn ($p) => ['title' => "“{$p->title}” sells more", 'text' => "{$p->now_n} pieces sold, {$p->old_n} before.", 'trust' => 'high', 'amount' => $p->change, 'link' => $p->product ? "/products/{$p->product->id}" : null, 'action' => $p->product ? 'Look at it' : null])->values()->all();
    }

    /** @return ?array{0: int, 1: int} */
    private static function visits(): ?array
    {
        $f = ChannelAccount::where('provider', 'google')->where('status', '!=', 'disconnected')->whereNotNull('funnel')->orderByDesc('synced_at')->first(['funnel'])?->funnel;

        return isset($f['now']['session_start'], $f['before']['session_start']) && $f['before']['session_start'] >= 100 ? [$f['now']['session_start'], $f['before']['session_start']] : null;
    }

    /** How much sales fell between the same two times a year ago, in percent. Null when they did not, or nobody knows. */
    private static function season(array $t, string $currency): ?int
    {
        $year = array_map(fn ($d) => $d->subYear(), $t);
        if (Order::where('placed_at', '<=', $year[0])->doesntExist()) {
            return null;
        }
        $sum = fn ($from, $to) => (float) Order::whereNotIn('status', Order::LOST)->where('currency', $currency)->where('placed_at', '>=', $from)->where('placed_at', '<=', $to)->sum('total');
        [$old, $new] = [$sum($year[0], $year[1]), $sum($year[2], $year[3])];

        return $old > 0 && $new <= 0.9 * $old ? (int) round(100 * (1 - $new / $old)) : null;
    }

    /** @return list<array{what: string, text: string, link: ?string}> */
    private static function unknown(CarbonImmutable $since): array
    {
        $list = [];
        if (! self::visits()) {
            $list[] = ['what' => 'How many people visited your shop', 'text' => 'Google Analytics is not connected, or has too few visits.', 'link' => '/connect/google'];
        }
        $last = ReportUpload::where('kind', 'orders')->groupBy('store_id')->selectRaw('store_id, MAX(created_at) as at')->toBase()->pluck('at', 'store_id');
        foreach (Store::where('status', 'connected')->where('platform', '!=', 'web')->get(['id', 'name', 'platform', 'mode', 'last_synced_at']) as $s) {
            $at = $s->mode === 'live' ? $s->last_synced_at : (isset($last[$s->id]) ? CarbonImmutable::parse($last[$s->id], 'UTC') : null);
            if ($at && $at->lt(now()->subDays($s->mode === 'live' ? 2 : 7))) {
                $list[] = ['what' => "Newer sales on {$s->name}", 'text' => 'The last figures are from '.$at->format('j M').'. A part of the difference can be missing orders.', 'link' => $s->mode === 'live' ? '/connect' : "/connect/report/{$s->platform}"];
            }
        }
        if ($n = CompetitorChange::where('kind', 'price')->where('created_at', '>=', $since)->count()) {
            $list[] = ['what' => 'Whether prices of other shops are the cause', 'text' => ($n === 1 ? 'One price' : "{$n} prices").' of shops you watch changed in this time. That is no proof.', 'link' => '/research/shops'];
        } elseif (Competitor::doesntExist()) {
            $list[] = ['what' => 'What similar shops did', 'text' => 'You watch no other shop yet.', 'link' => '/research/shops'];
        }

        return $list;
    }
}
