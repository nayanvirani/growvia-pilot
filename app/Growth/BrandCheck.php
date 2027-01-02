<?php

namespace App\Growth;

use App\Models\BrandProfile;
use App\Models\Competitor;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\ShopFact;

/** Does the shop sound the same everywhere? Own rules against own texts, and public pages of watched shops beside it. No AI. */
class BrandCheck
{
    private const MOST = 1000;

    public static function show(): array
    {
        $brand = BrandProfile::first();
        $never = array_values(array_filter($brand->banned_phrases ?? [], fn ($p) => trim((string) $p) !== ''));
        $found = [];
        $texts = 0;
        $look = function (string $group, string $title, string $text, string $link) use (&$found, &$texts, $never) {
            $texts++;
            foreach (self::faults($text, $never) as [$key, $say]) {
                $found[$key] ??= ['key' => $key, 'say' => $say, 'places' => []];
                $found[$key]['places'][] = compact('group', 'title', 'link');
            }
        };
        foreach (Product::with('store:id,name')->where('status', 'active')->latest('id')->limit(self::MOST)->get(['id', 'store_id', 'title', 'description']) as $p) {
            $look($p->store?->name ?? 'Shop', $p->title, $p->title.' '.strip_tags((string) $p->description), "/products/{$p->id}");
        }
        foreach (ContentItem::whereNotIn('status', ['archived', 'rejected'])->where('created_at', '>=', now()->subDays(90))->latest('id')->limit(300)->get(['id', 'title', 'body', 'type']) as $c) {
            $look('Posts and texts', $c->title, $c->title.' '.$c->body, "/studio/{$c->id}");
        }
        $bad = count(array_unique(array_merge([], ...array_values(array_map(fn ($f) => array_column($f['places'], 'link'), $found)))));
        usort($found, fn ($a, $b) => count($b['places']) <=> count($a['places']));

        return [
            'texts' => $texts, 'score' => $texts ? (int) round(100 * ($texts - $bad) / $texts) : null, 'rules' => ['never' => count($never), 'tone' => (bool) $brand?->tone],
            'found' => array_map(fn ($f) => ['key' => $f['key'], 'say' => $f['say'], 'count' => count($f['places']), 'places' => array_slice($f['places'], 0, 8)], array_slice($found, 0, 20)),
            'buyers' => self::buyers(), 'shops' => self::shops(),
        ];
    }

    /** @param list<string> $never @return list<array{0: string, 1: string}> */
    private static function faults(string $text, array $never): array
    {
        $found = [];
        foreach ($never as $p) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($p, '/').'(?![\p{L}\p{N}])/iu', $text)) {
                $found[] = ['never:'.mb_strtolower($p), "Says “{$p}”, which is on your list of words to avoid"];
            }
        }
        if (preg_match('/!{2,}/', $text)) {
            $found[] = ['loud', 'Uses several exclamation marks in a row'];
        }
        // Short words in capitals are often sizes or names, such as GSM or UNESCO. Three long ones in a row are shouting.
        if (preg_match('/\b\p{Lu}{4,}(?:\s+\p{Lu}{4,}){2,}\b/u', $text)) {
            $found[] = ['capitals', 'Writes whole lines in CAPITAL letters'];
        }

        return $found;
    }

    private static function buyers(): ?array
    {
        $q = Review::where('written_on', '>=', now()->subYear()->toDateString());
        $n = (clone $q)->whereNotNull('stars')->count();
        if (! $n) {
            return null;
        }
        $topics = [];
        foreach ((clone $q)->whereNotNull('topics')->latest('id')->limit(2000)->get(['topics', 'stars']) as $r) {
            foreach ($r->topics as $t) {
                $topics[$t]['all'] = ($topics[$t]['all'] ?? 0) + 1;
                $topics[$t]['bad'] = ($topics[$t]['bad'] ?? 0) + (int) ($r->stars !== null && $r->stars <= 2);
            }
        }
        uasort($topics, fn ($a, $b) => $b['all'] <=> $a['all']);

        return ['stars' => round((float) (clone $q)->avg('stars'), 1), 'reviews' => $n, 'topics' => array_map(fn ($k, $t) => ['name' => Reviews::TOPICS[$k][0] ?? $k, 'all' => $t['all'], 'bad' => $t['bad']], array_slice(array_keys($topics), 0, 4), array_slice($topics, 0, 4))];
    }

    private static function shops(): array
    {
        $list = Competitor::where('status', 'ok')->orderBy('name')->limit(4)->get(['name', 'url', 'currency', 'delivery', 'says', 'offer', 'snapshot', 'checked_at']);
        $own = Product::where('status', 'active')->where('price', '>', 0)->limit(2000)->get(['price', 'currency'])->groupBy('currency')->sortByDesc(fn ($g) => $g->count());
        $middle = fn ($prices) => $prices->count() < 3 ? null : round((float) $prices->median(), 2);
        $mine = ['name' => 'You', 'url' => null, 'currency' => $own->keys()->first(), 'middle' => $own->isEmpty() ? null : $middle($own->first()->pluck('price')), 'delivery' => ShopFact::where('topic', 'shipping')->where('status', 'confirmed')->latest('id')->value('text'), 'says' => null, 'offer' => null, 'checked_at' => null];

        return $list->isEmpty() ? [] : [$mine, ...$list->map(fn ($c) => $c->only(['name', 'url', 'currency', 'delivery', 'says', 'offer', 'checked_at']) + ['middle' => $middle(collect($c->snapshot['products'] ?? [])->pluck(1)->filter(fn ($p) => $p > 0))])->all()];
    }
}
