<?php

namespace App\Catalog;

use App\Models\ContentItem;
use App\Models\Product;
use App\Stores\Markets;

/** The form each marketplace wants a listing in, and how well a listing fits it. Plain counting, no AI. */
class MarketTexts
{
    /** Usual limits, in characters. "words" counts bytes, because Amazon does. The marketplace decides in the end. */
    private const USUAL = ['title' => 150, 'bullets' => 5, 'bullet' => 250, 'words' => 200, 'pictures' => 5];

    private const RULES = [
        'amazon' => ['title' => 200, 'bullets' => 5, 'bullet' => 255, 'words' => 200, 'pictures' => 7],
        'ebay' => ['title' => 80, 'bullets' => 5, 'bullet' => 250, 'words' => 0, 'pictures' => 5],
        'etsy' => ['title' => 140, 'bullets' => 0, 'bullet' => 0, 'words' => 250, 'pictures' => 5],
    ];

    /** Words that marketplaces refuse or that nobody can prove. */
    private const REFUSED = ['best seller', 'bestseller', 'cheapest', 'lowest price', 'free shipping', 'free delivery', 'guaranteed', '100% original', '100% genuine', 'limited offer', 'hot sale', 'discount', 'no. 1', 'number one'];

    /** @return array<string, string> */
    public static function markets(): array
    {
        return array_map(fn ($m) => $m[0], array_diff_key(Markets::REPORTS, ['other' => 1])) + ['etsy' => 'Etsy'];
    }

    public static function rules(string $market): array
    {
        return self::RULES[$market] ?? self::USUAL;
    }

    /** Hidden search words without those of the title, without doubles and short enough. */
    public static function words(string $words, string $title, int $bytes): string
    {
        $split = fn (string $t) => preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($t), -1, PREG_SPLIT_NO_EMPTY);
        $kept = '';
        foreach (array_diff(array_unique($split($words)), $split($title)) as $w) {
            if (strlen($kept) + strlen($w) + 1 > $bytes) {
                break;
            }
            $kept = ltrim("{$kept} {$w}");
        }

        return $kept;
    }

    /** @param array{title: string, body: ?string, bullets: list<string>, words: string} $text */
    public static function check(string $market, Product $p, array $text): array
    {
        $r = self::rules($market);
        $name = self::markets()[$market] ?? $market;
        $all = mb_strtolower("{$text['title']} {$text['body']} ".implode(' ', $text['bullets'])." {$text['words']}");
        $refused = array_values(array_filter(self::REFUSED, fn ($w) => str_contains($all, $w)));
        $long = array_filter($text['bullets'], fn ($b) => mb_strlen($b) > $r['bullet']);
        $twice = array_keys(array_filter(array_count_values(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text['title']), -1, PREG_SPLIT_NO_EMPTY)), fn ($n) => $n > 2));
        $pictures = count($p->images ?? []);
        $size = preg_match('/\d\s*(x|×|cm|mm|m\b|inch|in\b|"|g\b|kg|ml|l\b)|\b(set|pack) of \d|\b(xs|s|m|l|xl|xxl|free size)\b/i', $text['title']);
        $checks = array_values(array_filter([
            ['Title fits', mb_strlen($text['title']).' of '.$r['title'].' characters', mb_strlen($text['title']) <= $r['title'] && mb_strlen($text['title']) >= 20, 20],
            ['Title has a size or a number of pieces', null, (bool) $size, 10],
            ['No word three times in the title', $twice ? implode(', ', $twice) : null, ! $twice, 5],
            $r['bullets'] ? [$r['bullets'].' short points', 'You have '.count($text['bullets']).($long ? '. '.count($long).' too long' : ''), count($text['bullets']) >= $r['bullets'] && ! $long, 20] : null,
            ['Description has 150 characters or more', null, mb_strlen((string) $text['body']) >= 150, 15],
            $r['words'] ? ['Hidden search words', strlen($text['words']).' of '.$r['words'], $text['words'] !== '' && strlen($text['words']) <= $r['words'], 10] : null,
            [$r['pictures'].' pictures', "You have {$pictures}", $pictures >= $r['pictures'], 10],
            ['Details like colour and material', null, (bool) $p->specs, 5],
            ['No words the marketplaces refuse', $refused ? implode(', ', $refused) : null, ! $refused, 5],
        ]));
        $most = array_sum(array_column($checks, 3));

        return ['name' => $name, 'score' => (int) round(100 * array_sum(array_map(fn ($c) => $c[2] ? $c[3] : 0, $checks)) / $most), 'checks' => array_map(fn ($c) => ['label' => $c[0], 'text' => $c[1], 'passed' => $c[2]], $checks)];
    }

    /** The same product in a shop on this marketplace that takes texts by itself. Null means: as a file. */
    public static function live(ContentItem $item): ?Product
    {
        $p = $item->product;
        $there = $p ? Matches::of($p)->with('store')->whereHas('store', fn ($q) => $q->where('platform', $item->channel)->where('mode', 'live')->where('status', '!=', 'disconnected'))->orderBy('id')->first() : null;

        return $there && Markets::takes($there->store, 'texts') ? $there : null;
    }

    /** What is sent. Only Amazon has own places for the short points and the hidden words. */
    public static function change(ContentItem $item, Product $there): array
    {
        $points = $item->meta['bullets'] ?? [];
        $own = $item->channel === 'amazon';
        $known = array_column(array_filter($there->specs ?? [], fn ($s) => ($s['name'] ?? '') === 'Point'), 'value');

        return [
            'product_id' => $there->id,
            'before' => $there->only(['title', 'description']) + ($own ? ['points' => implode("\n", $known)] : []),
            'changes' => ['title' => $item->title] + ($own ? ['description' => $item->body, 'points' => implode("\n", $points), 'search_words' => $item->meta['search_words'] ?? null]
                : ['description' => trim(implode("\n", array_map(fn ($b) => "- {$b}", $points))."\n\n".$item->body)]),
        ];
    }

    public static function ofItem(ContentItem $item): array
    {
        return ['title' => $item->title, 'body' => $item->body, 'bullets' => $item->meta['bullets'] ?? [], 'words' => $item->meta['search_words'] ?? ''];
    }

    /** Words buyers use that this listing does not have yet. */
    public static function buyerWords(Product $p, array $text): array
    {
        $all = mb_strtolower("{$text['title']} {$text['body']} ".implode(' ', $text['bullets'])." {$text['words']}");

        return array_map(fn ($w) => ['word' => $w, 'used' => ! array_any(preg_split('/\s+/u', mb_strtolower($w), -1, PREG_SPLIT_NO_EMPTY), fn ($x) => ! str_contains($all, $x))], array_slice(Keywords::for($p), 0, 10));
    }

    /** @return iterable<list<string|null>> One row per product with an approved text */
    public static function rows(string $market): iterable
    {
        $newest = ContentItem::where('type', 'market_listing')->where('channel', $market)->whereIn('status', ['approved', 'published'])->whereNotNull('product_id')->groupBy('product_id')->selectRaw('MAX(id)');
        $points = self::rules($market)['bullets'];
        foreach (ContentItem::with('product')->whereIn('id', $newest)->orderBy('id')->lazy(200) as $item) {
            $p = $item->product;
            // The code this marketplace knows, when the product was matched with a listing there.
            $there = Matches::of($p)->whereHas('store', fn ($q) => $q->where('platform', $market))->first(['sku', 'external_id']);
            yield [$there->sku ?? $p->sku ?? $p->external_id, $item->title, $item->body, ...array_pad(array_slice($item->meta['bullets'] ?? [], 0, $points), $points, ''), $item->meta['search_words'] ?? '', $p->price, $p->images[0] ?? ''];
        }
    }

    public static function header(string $market): array
    {
        $points = self::rules($market)['bullets'];

        return ['sku', 'title', 'description', ...($points ? array_map(fn ($n) => "point_{$n}", range(1, $points)) : []), 'search_words', 'price', 'image'];
    }
}
