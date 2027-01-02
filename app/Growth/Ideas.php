<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Catalog\Prices;
use App\Models\Competitor;
use App\Models\Idea;
use App\Models\Keyword;
use App\Models\Product;
use App\Models\SearchFigure;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Words;
use App\Tenancy\TenantContext;

/**
 * What the shop could sell next. The AI only has ideas and says how well they fit. Every figure is counted
 * from the shop's own search words, the watched shops and the owner's costs. Nobody knows what others really sell.
 */
class Ideas
{
    public const CREDITS = 3;

    /** Points of each part. Together 100. */
    private const POINTS = ['demand' => 30, 'others' => 20, 'left' => 30, 'fits' => 20];

    /** People must have searched this often before it counts as a gap. */
    private const SEARCHED = 20;

    /** Search words for which the shop has nothing, most wanted first. @return list<array{word: string, views: int, near: ?array}> */
    public static function gaps(int $most = 20): array
    {
        $own = self::own();
        $found = [];
        foreach (SearchFigure::where('kind', 'word')->where('views', '>=', self::SEARCHED)->orderByDesc('views')->limit(400)->get(['name', 'views']) as $w) {
            $words = Words::of($w->name);
            if (count($words) < 2) {
                continue; // One word is too little to know what somebody wants.
            }
            [$best, $share] = [null, 0.0];
            foreach ($own as $p) {
                $s = Words::share($words, $p['words']);
                if ($s > $share) {
                    [$best, $share] = [$p, $s];
                }
            }
            // No word fits: it may be the name of the shop or something else entirely, so it must fit partly.
            if ($share > 0 && $share < 1) {
                $found[] = ['word' => $w->name, 'views' => (int) $w->views, 'near' => $share >= 0.5 ? ['id' => $best['id'], 'title' => $best['title'], 'sold_out' => $best['stock'] !== null && $best['stock'] <= 0] : null];
            }
        }

        return array_slice($found, 0, $most);
    }

    /** The counted side of an idea. @param ?array $seen from seen(), when many are counted at once */
    public static function measure(Idea $i, Tenant $tenant, ?array $seen = null): array
    {
        $seen ??= self::seen();
        $words = Words::of($i->name);
        $enough = fn (array $other) => count(array_intersect($words, $other)) >= min(2, count($words)) && Words::share($words, $other) >= 0.6;
        $views = array_sum(array_map(fn ($w) => $enough($w['words']) ? $w['views'] : 0, $seen['searched']));
        $known = $seen['searched'] !== [];
        $shops = $prices = [];
        foreach ($seen['shops'] as $s) {
            foreach ($s['products'] as [$their, $price]) {
                if ($enough($their)) {
                    $shops[$s['name']] = true;
                    if ($price && $s['currency'] === $seen['currency']) {
                        $prices[] = $price;
                    }
                }
            }
        }
        sort($prices);
        $r = Prices::rules($tenant);
        $mid = $prices ? $prices[intdiv(count($prices), 2)] : null;
        $price = $i->price ?? $mid;
        $percent = fn (?float $p) => $p && $i->cost !== null && $tenant->pricing !== null ? (int) round(100 * Prices::left($p, $i->cost, $r) / ($p / (1 + $r['tax'] / 100))) : null;
        $left = $percent($price);
        $has = count($shops);
        $part = [
            'demand' => $known ? min(1, $views / 300) : null,
            'others' => $seen['shops'] ? ($has === 0 ? 0.7 : max(0.1, 1 - 0.18 * $has)) : null, // Nobody sells it: a chance, or a sign that nobody wants it.
            'left' => $left === null ? null : max(0, min(1, $left / 40)),
            'fits' => $i->fits ? ($i->fits - 1) / 4 : null,
        ];
        $open = array_keys(array_filter($part, fn ($v) => $v === null));
        $score = 0;
        foreach (self::POINTS as $key => $points) {
            $score += $points * ($part[$key] ?? 0.3); // Not known counts as weak, never as good.
        }

        return [
            'views' => $known ? $views : null, 'shops' => $seen['shops'] ? $has : null, 'of_shops' => count($seen['shops']), 'names' => array_slice(array_keys($shops), 0, 3), 'low' => $prices[0] ?? null, 'high' => $prices ? end($prices) : null, 'price' => $price,
            'left' => $left, 'left_low' => $percent($i->price ?? $prices[0] ?? null), 'left_high' => $percent($i->price ?? ($prices ? end($prices) : null)), 'score' => (int) round($score), 'unknown' => $open,
            'trust' => count($open) === 0 ? 'high' : (count($open) <= 2 ? 'medium' : 'low'),
        ];
    }

    /** What every idea is compared with. Read once for a whole list. */
    public static function seen(): array
    {
        return [
            'searched' => SearchFigure::where('kind', 'word')->orderByDesc('views')->limit(1000)->get(['name', 'views'])->map(fn ($w) => ['words' => Words::of($w->name), 'views' => (int) $w->views])->all(),
            'shops' => Competitor::where('status', 'ok')->get(['name', 'currency', 'snapshot'])->map(fn ($c) => ['name' => $c->name, 'currency' => $c->currency, 'products' => array_map(fn ($p) => [Words::of($p[0]), $p[1]], array_values($c->snapshot['products'] ?? []))])->all(),
            'currency' => Prices::rules(app(TenantContext::class)->tenant())['currency'],
        ];
    }

    /** New ideas from the AI. Costs of products never go along. */
    public function look(AiRouter $ai, Prompts $prompts, ?string $wish): int
    {
        $own = Product::where('status', 'active')->orderByDesc('score')->limit(60)->pluck('title')->all();
        $theirs = Competitor::where('status', 'ok')->get(['snapshot'])->flatMap(fn ($c) => array_slice(array_column($c->snapshot['products'] ?? [], 0), 0, 30))->unique()->take(90)->values()->all();
        $known = Idea::pluck('name')->all();
        $data = $ai->run($prompts->ideas($own, array_column(self::gaps(), 'word'), $theirs, Keyword::where('hidden', false)->latest('id')->limit(40)->pluck('word')->all(), $known, $wish))->data;
        $names = array_map(mb_strtolower(...), [...$known, ...$own]);
        $n = 0;
        foreach (array_slice($data['ideas'], 0, 12) as $i) {
            $name = mb_substr(trim($i['name']), 0, 150);
            if ($name === '' || in_array(mb_strtolower($name), $names, true)) {
                continue;
            }
            $names[] = mb_strtolower($name);
            Idea::create(['kind' => $i['kind'] === 'niche' ? 'niche' : 'product', 'name' => $name, 'why' => mb_substr($i['why'], 0, 600), 'source' => 'ai', 'fits' => max(1, min(5, $i['fits']))]);
            $n++;
        }
        Audit::log('ideas.found', null, ['ideas' => $n]);

        return $n;
    }

    /** @return list<array{id: int, title: string, stock: ?int, words: list<string>}> */
    private static function own(): array
    {
        return Product::where('status', 'active')->limit(3000)->get(['id', 'title', 'stock', 'tags'])->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'stock' => $p->stock, 'words' => Words::of($p->title.' '.implode(' ', $p->tags ?? []))])->all();
    }
}
