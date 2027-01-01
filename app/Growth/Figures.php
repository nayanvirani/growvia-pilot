<?php

namespace App\Growth;

use App\Catalog\Stock;
use App\Models\CampaignMetric;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Reports\Buyers;
use App\Reports\Metrics;
use App\Reports\Sales;
use Carbon\CarbonImmutable;

/** The figures of one shop, counted and added up. No buyer, and nothing about what the owner pays or earns on a piece. */
class Figures
{
    /** Pieces sold per product in the last days and in the same time before. The biggest differences come first. */
    public static function movers(int $days, int $limit = 12): array
    {
        $now = CarbonImmutable::now();
        [$start, $before] = [$now->subDays($days), $now->subDays(2 * $days)];
        $rows = OrderItem::sold()->where('placed_at', '>=', $before)->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref', 'currency')
            ->selectRaw('orders.store_id, product_ref, currency, MAX(order_items.title) as title, SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END) as units, SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END) as units_before, SUM(CASE WHEN placed_at >= ? THEN order_items.total ELSE 0 END) as sales, SUM(CASE WHEN placed_at < ? THEN order_items.total ELSE 0 END) as sales_before', [$start, $start, $start, $start])
            ->toBase()->get()->sortByDesc(fn ($r) => abs($r->sales - $r->sales_before))->take($limit);

        return $rows->map(fn ($r) => ['product' => $r->title, 'pieces' => (int) $r->units, 'pieces_before' => (int) $r->units_before, 'pieces_change' => (int) $r->units - (int) $r->units_before, 'sales' => round((float) $r->sales, 2), 'sales_before' => round((float) $r->sales_before, 2), 'sales_change' => round($r->sales - $r->sales_before, 2), 'currency' => $r->currency])->values()->all();
    }

    /** Whether there are orders from twice as long ago, so that two periods can be compared. */
    public static function comparable(int $days): bool
    {
        $first = Order::min('placed_at');

        return $first !== null && CarbonImmutable::parse($first, 'UTC')->lte(now()->subDays(2 * $days));
    }

    /** Visits of the last 30 days, or null when nobody counts them. */
    public static function visits(): ?int
    {
        $rows = CampaignMetric::where('source', 'google_analytics')->get(['figures']);

        return $rows->isEmpty() ? null : (int) $rows->sum(fn ($m) => $m->figures['sessions'] ?? 0);
    }

    /** Ad spending of the last 30 days, split by currency. Null without an ad account. */
    public static function ads(): ?array
    {
        $rows = CampaignMetric::whereIn('source', ['meta_ads', 'google_ads'])->get(['source', 'campaign_name', 'figures']);

        return $rows->isEmpty() ? null : $rows->groupBy(fn ($m) => $m->figures['currency'] ?? '')->map(fn ($g, $currency) => [
            'currency' => $currency ?: null, 'spend' => round($g->sum(fn ($m) => $m->figures['spend'] ?? 0), 2), 'clicks' => (int) $g->sum(fn ($m) => $m->figures['clicks'] ?? 0),
            // Meta only counts orders when the shop sends them, so a zero from Meta alone means "not known".
            'conversions' => $g->contains(fn ($m) => $m->source === 'google_ads' || ($m->figures['results'] ?? 0) > 0) ? round($g->sum(fn ($m) => $m->figures['results'] ?? $m->figures['conversions'] ?? 0), 1) : null,
        ])->sortByDesc('spend')->values()->all();
    }

    /** @return list<array{what: string, connect: ?string}> What nobody can know yet, and the page that changes it. */
    public static function missing(): array
    {
        return array_values(array_filter([
            Order::exists() ? null : ['what' => 'Orders', 'connect' => '/connect'],
            self::visits() === null ? ['what' => 'Visits', 'connect' => '/connect/google'] : null,
            self::ads() === null ? ['what' => 'Ad spending', 'connect' => '/connect'] : null,
        ]));
    }

    /** Everything an answer may be built from. */
    public static function all(Tenant $tenant): array
    {
        $sales = function (int $days) use ($tenant) {
            $s = Sales::period($days, $tenant->timezone);

            return array_map(fn ($c) => ['currency' => $c['currency'], 'orders' => $c['orders'], 'sales' => $c['total']] + ($s['comparable'] ? ['orders_before' => $c['earlier_orders'], 'orders_change' => $c['orders'] - $c['earlier_orders'], 'sales_before' => $c['earlier'], 'sales_change' => round($c['total'] - $c['earlier'], 2)] : []), $s['currencies']);
        };
        $metrics = CampaignMetric::latest('id')->limit(60)->get(['source', 'campaign_name', 'figures'])->map(fn ($m) => ['from' => $m->source, 'name' => $m->campaign_name] + $m->figures)->all();
        $buyers = Buyers::overview($tenant->timezone);

        return [
            'today' => now($tenant->timezone)->toDateString(), 'sales_last_7_days' => $sales(7), 'sales_last_30_days' => $sales(30), 'sales_last_91_days' => $sales(91), 'can_compare_30_days' => self::comparable(30),
            'products_30_days_compared_with_30_days_before' => self::movers(30),
            'runs_out_soon' => array_map(fn ($p) => ['product' => $p['title'], 'pieces_left' => $p['stock'], 'days_left' => $p['left'], 'suggested_order' => $p['order']], array_slice(Stock::runningOut(), 0, 10)),
            'in_stock_but_not_sold' => Stock::standingStill()->limit(8)->get()->map(fn ($p) => ['product' => $p->title, 'pieces' => $p->stock])->all(),
            'listings' => Metrics::counts(Product::class, ['total' => '1 = 1', 'good' => 'score >= 80', 'weak' => 'score < 50']),
            'weakest_listings' => Product::where('status', 'active')->where('score', '<', 80)->orderBy('score')->limit(8)->get(['title', 'score'])->toArray(),
            'new_listings_before_and_after' => array_map(fn ($r) => ['product' => $r['title'], 'days' => $r['days'], 'pieces_before' => $r['before'], 'pieces_after' => $r['after']], Sales::listings()),
            'visits_30_days' => self::visits(), 'ads_30_days' => self::ads(), 'results_of_channels_30_days' => $metrics,
            'leads_by_status' => Lead::groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status')->all(), 'leads_by_country' => Lead::whereNotNull('country')->groupBy('country')->selectRaw('country, COUNT(*) as n')->orderByDesc('n')->limit(8)->toBase()->pluck('n', 'country')->all(),
            'texts_published_30_days' => ContentItem::where('published_at', '>=', now()->subDays(30))->count(),
            'orders_180_days' => array_intersect_key($buyers, array_flip(['orders', 'weekdays', 'parts', 'countries', 'value', 'several'])),
            'not_known' => [...array_column(self::missing(), 'what'), 'Which buyers come back', 'What a buyer did on the shop page', 'What the owner pays for products, and the profit'],
        ];
    }
}
