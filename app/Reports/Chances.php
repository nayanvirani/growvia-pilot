<?php

namespace App\Reports;

use App\Catalog\Prices;
use App\Catalog\Stock;
use App\Contacts\Returning;
use App\Growth\AdStart;
use App\Growth\Ideas;
use App\Models\Decision;
use App\Models\Order;
use App\Models\Product;
use App\Models\SearchFigure;
use App\Models\Tenant;

/** Where more is possible, in one list. Each one says how it was counted, and its score has four open parts. No AI. */
class Chances
{
    /** Points of each part. Together 100. */
    public const POINTS = ['value' => 40, 'trust' => 25, 'work' => 20, 'undo' => 15];

    private const TRUST = ['high' => 1, 'medium' => 0.6, 'low' => 0.25];

    private const WORK = ['small' => 1, 'medium' => 0.6, 'large' => 0.2];

    /** This share of a month of sales gets all points for money. */
    private const MUCH = 0.05;

    /** Days a chance stays away after somebody said no. */
    private const SILENT = 90;

    /** @return list<array> The best first */
    public static function find(Tenant $tenant): array
    {
        $currency = Prices::rules($tenant)['currency'];
        $month = (float) Order::whereNotIn('status', Order::LOST)->where('currency', $currency)->where('placed_at', '>=', now()->subDays(30))->sum('total');
        $products = Forecast::products($tenant);
        $list = [...self::restock($products, $currency), ...self::together($products['items'], $currency), ...self::searched(), ...self::people($tenant, $currency), ...self::shelf($currency), ...self::listings($products['items'], $currency), ...self::abroad()];
        $away = Decision::whereNotNull('key')->where(fn ($q) => $q->where('status', 'waiting')->orWhere('created_at', '>', now()->subDays(self::SILENT)))->pluck('key')->all();
        $list = array_filter($list, fn ($c) => ! in_array($c['key'], $away, true));
        $list = array_map(function ($c) use ($month, $currency) {
            $middle = $c['low'] === null ? null : ($c['low'] + $c['high']) / 2;
            $parts = [
                // An amount nobody knows counts as weak, never as good.
                'value' => round(self::POINTS['value'] * ($middle === null || $month <= 0 ? 0.3 : min(1, $middle / (self::MUCH * $month)))), 'trust' => round(self::POINTS['trust'] * self::TRUST[$c['trust']]),
                'work' => round(self::POINTS['work'] * self::WORK[$c['work']]), 'undo' => round(self::POINTS['undo'] * $c['undo']),
            ];
            $nice = fn (?float $v) => $v === null || $v <= 0 ? null : round($v, 1 - (int) floor(log10($v)));

            return ['low' => $nice($c['low']), 'high' => $nice($c['high']), 'currency' => $currency, 'parts' => $parts, 'score' => (int) array_sum($parts)] + $c;
        }, $list);
        usort($list, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($list, 0, 20);
    }

    private static function chance(string $key, string $title, string $text, string $how, string $link, string $action, ?float $low, ?float $high, string $work, string $trust, float $undo, bool $once = false, ?int $product = null): array
    {
        return compact('key', 'title', 'text', 'how', 'link', 'action', 'low', 'high', 'work', 'trust', 'undo', 'once', 'product');
    }

    private static function restock(array $products, string $currency): array
    {
        $out = array_filter($products['items'], fn ($p) => $p['stock'] === 0 && $p['price'] && $p['currency'] === $currency && $p['stage'] !== 'ending');

        return array_map(fn ($p) => self::chance("restock:{$p['id']}", "Bring “{$p['title']}” back", "{$p['low']} to {$p['high']} pieces could sell in 30 days, and there are none.", 'Forecast of pieces times your price. New pieces cost money first.',
            "/decisions/new?product={$p['id']}&about=stock", 'Compare options', $p['low'] * $p['price'], $p['high'] * $p['price'], 'medium', $p['low'] <= 0 ? 'low' : ($p['high'] > 2 * $p['low'] ? 'medium' : 'high'), 0, false, $p['id']), array_slice(array_values($out), 0, 3));
    }

    /** Two products that are often bought together can be offered together. */
    private static function together(array $items, string $currency): array
    {
        $known = array_column($items, null, 'id');
        $list = [];
        foreach (Buyers::overview('UTC')['pairs'] ?? [] as $pair) {
            [$a, $b] = [$known[$pair['a']['id']] ?? null, $known[$pair['b']['id']] ?? null];
            if (! $a || ! $b || ! $b['price'] || ! $a['price'] || $a['currency'] !== $currency || $b['currency'] !== $currency) {
                continue;
            }
            [$less, $add] = $a['likely'] >= $b['likely'] ? [$a, $b] : [$b, $a];
            $list[] = self::chance("together:{$a['id']}:{$b['id']}", "Offer “{$a['title']}” and “{$b['title']}” together", "{$pair['orders']} orders had both.", "If 3 to 10 of 100 buyers of “{$less['title']}” also take the other one. This share is a guess.",
                '/campaigns/offers/new', 'Plan an offer', 0.03 * $less['likely'] * $add['price'], 0.10 * $less['likely'] * $add['price'], 'small', 'medium', 1);
        }

        return array_slice($list, 0, 3);
    }

    private static function searched(): array
    {
        $list = [];
        foreach (array_slice(Ideas::gaps(), 0, 3) as $g) {
            $list[] = self::chance('gap:'.mb_substr($g['word'], 0, 120), "People look for “{$g['word']}”, and you have none", number_format($g['views']).' times your shop was shown in Google for it.'.($g['near'] ? " You have “{$g['near']['title']}”".($g['near']['sold_out'] ? ', sold out.' : '.') : ''),
                'Google Search Console. Nobody can say how many would buy.', '/new-products/gaps', 'Look', null, null, 'large', 'low', 0.5);
        }
        $near = SearchFigure::where('kind', 'word')->whereBetween('position', [4, 20])->where('views', '>=', 30)->selectRaw('COUNT(*) as n, SUM(views) as views, SUM(clicks) as clicks')->toBase()->first();
        if ($near->n >= 3) {
            $list[] = self::chance('near', "{$near->n} search words are close to the top of Google", number_format($near->views).' views and '.number_format($near->clicks).' visits. Better texts can bring more of them.', 'Google Search Console. The money depends on how many visitors buy.', '/research/search?show=chances', 'See the words', null, null, 'small', 'medium', 1);
        }

        return $list;
    }

    private static function people(Tenant $tenant, string $currency): array
    {
        $o = app(Returning::class)->overview($tenant->id);
        $value = (float) (Order::whereNotIn('status', Order::LOST)->where('currency', $currency)->where('placed_at', '>=', now()->subDays(180))->avg('total') ?? 0);
        $say = ['leaving' => ['may be leaving', 2, 8], 'lost' => ['have not bought for 6 months', 1, 4], 'refill' => ['may need something again', 3, 10]];
        $list = [];
        foreach ($o['groups'] as $g) {
            if (! isset($say[$g['key']]) || $g['agreed'] < 10) {
                continue;
            }
            [$words, $low, $high] = $say[$g['key']];
            $list[] = self::chance("people:{$g['key']}", "Write to {$g['agreed']} customers who {$words}", "{$g['customers']} are in this group. Only those who agreed get an e-mail.", "If {$low} to {$high} of 100 order once, at your average order. This share is a guess.",
                '/customers/returning', 'Look', $g['agreed'] * $low / 100 * $value, $g['agreed'] * $high / 100 * $value, 'small', 'medium', 1, true);
        }

        return $list;
    }

    private static function shelf(string $currency): array
    {
        $still = Stock::standingStill()->where('products.currency', $currency)->limit(50)->get();
        $worth = $still->sum(fn ($p) => $p->price * $p->stock);

        return $worth <= 0 ? [] : [self::chance('shelf', $still->count() === 1 ? "“{$still[0]->title}” does not sell" : ($still->count() === 50 ? '50 or more' : $still->count()).' products in stock do not sell', 'Nobody bought them for '.Stock::STILL.' days. At full price they are worth '.$currency.' '.number_format($worth).'.',
            'If an offer sells 5 to 20 of 100 pieces at 20% less. This share is a guess.', '/products/still', 'See them', 0.05 * 0.8 * $worth, 0.20 * 0.8 * $worth, 'small', 'medium', 0.7, true)];
    }

    /** Products that sell although their page is weak. */
    private static function listings(array $items, string $currency): array
    {
        $sell = array_filter($items, fn ($p) => $p['price'] && $p['currency'] === $currency);
        $weak = Product::whereIn('id', array_column($sell, 'id'))->where('score', '<', 60)->pluck('score', 'id');
        $sell = array_values(array_filter($sell, fn ($p) => isset($weak[$p['id']]) && $p['stock'] !== 0));

        return array_map(fn ($p) => self::chance("listing:{$p['id']}", "Better texts for “{$p['title']}”", "It sells, but its page has only {$weak[$p['id']]} of 100 points.", 'If a better page sells 2 to 10 of 100 more. This share is a guess.', "/products/{$p['id']}", 'Improve it',
            0.02 * $p['likely'] * $p['price'], 0.10 * $p['likely'] * $p['price'], 'small', 'medium', 1, false, $p['id']), array_slice($sell, 0, 3));
    }

    /** A second country that orders by itself. */
    private static function abroad(): array
    {
        $c = Order::whereNotIn('status', Order::LOST)->whereNotNull('country')->where('placed_at', '>=', now()->subDays(180))->groupBy('country')->selectRaw('country, COUNT(*) as n')->orderByDesc('n')->orderBy('country')->limit(2)->toBase()->get();
        $name = AdStart::COUNTRIES[$c[1]->country ?? ''][0] ?? $c[1]->country ?? '';

        return ($c[1]->n ?? 0) < 5 ? [] : [self::chance("country:{$c[1]->country}", "Sell more in {$name}", "{$c[1]->n} orders came from there in 6 months.", 'Your orders. What a new country brings depends on delivery, price and rules.', '/analytics/buyers', 'See where buyers are', null, null, 'large', 'low', 0.5)];
    }
}
