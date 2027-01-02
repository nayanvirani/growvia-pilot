<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Models\Product;
use App\Models\Review;
use App\Models\Store;
use App\Support\UserError;
use Illuminate\Database\Eloquent\Builder;

/** What buyers write: sorted by topic, with what to do about it. Reviews are only read, never written or hidden. */
class Reviews
{
    /** Key => name, words that belong to it, what to do when buyers are unhappy. */
    public const TOPICS = [
        'size' => ['Size', ['size', 'small', 'smaller', 'bigger', 'large', 'tight', 'loose', 'short', 'fit', 'fitting', 'chota', 'chhota', 'bada'], 'Put the size in the title and show it in a picture'],
        'colour' => ['Colour', ['colour', 'color', 'colours', 'colors', 'fade', 'fades', 'faded', 'bleed', 'bleeds', 'shade', 'dull', 'rang'], 'Show the colour in daylight and say how to wash it'],
        'picture' => ['Not like the picture', ['picture', 'photo', 'image', 'different', 'wrong', 'shown', 'described', 'description'], 'Compare your pictures and text with the real product'],
        'quality' => ['Quality', ['quality', 'material', 'fabric', 'cloth', 'stitching', 'print', 'thin', 'soft', 'cheap', 'finish', 'kapda'], 'Say the material and its weight clearly, and check your supplier'],
        'damage' => ['Damaged or broken', ['damaged', 'damage', 'broken', 'defective', 'torn', 'hole', 'stain', 'stained', 'scratched', 'leaking', 'kharab', 'toota'], 'Check the packing and look at each piece before it leaves'],
        'delivery' => ['Delivery', ['delivery', 'delivered', 'late', 'delay', 'delayed', 'shipping', 'courier', 'fast', 'arrived', 'packaging', 'packing', 'packed'], 'Name a delivery time you can keep'],
        'missing' => ['Something missing', ['missing', 'incomplete', 'less', 'only', 'received'], 'Write in the title how many pieces are inside'],
        'price' => ['Price', ['price', 'expensive', 'costly', 'overpriced', 'value', 'worth', 'money', 'mehenga'], 'Explain what makes it worth the price'],
        'service' => ['Service', ['service', 'support', 'refund', 'replacement', 'response', 'reply', 'seller'], 'Answer within one day and say how you help'],
    ];

    public const MOST_FOR_AI = 40;

    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    /** @return list<string>|null Null when the words say nothing, so that the AI can look at it */
    public static function topics(?string $text): ?array
    {
        if (trim((string) $text) === '') {
            return [];
        }
        $words = array_flip(preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY));
        $weak = ['less', 'only', 'received', 'different', 'shown', 'seller', 'short', 'arrived', 'cheap']; // Mean something only together with another word.
        $found = [];
        foreach (self::TOPICS as $key => [, $list]) {
            $hits = array_intersect_key($words, array_flip($list));
            if (array_diff_key($hits, array_flip($weak)) || count($hits) > 1) {
                $found[] = $key;
            }
        }

        return array_slice($found, 0, 3) ?: null;
    }

    public static function mood(?int $stars): string
    {
        return match (true) {
            $stars === null => 'unknown', $stars <= 2 => 'bad', $stars === 3 => 'mixed', default => 'good'
        };
    }

    /** Reads new reviews once. What the words do not tell stays open. */
    public function sort(): void
    {
        Review::whereNull('topics')->latest('id')->limit(500)->get()->each(function ($r) {
            if (($topics = self::topics($r->text)) !== null) {
                Review::whereKey($r->id)->toBase()->update(['topics' => json_encode($topics)]);
            }
        });
    }

    /** Reviews a connected shop gives. @param list<array> $rows */
    public static function keep(Store $store, array $rows): void
    {
        $rows = array_map(fn ($r) => ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'topics' => ($t = self::topics($r['text'])) === null ? null : json_encode($t), 'created_at' => now(), 'updated_at' => now()] + $r, $rows);
        foreach (array_chunk($rows, 200) as $chunk) {
            Review::upsert($chunk, ['store_id', 'external_id'], ['stars', 'text', 'updated_at']);
        }
    }

    public function overview(?int $store): array
    {
        $this->sort();
        $in = fn (): Builder => Review::when($store, fn ($q) => $q->where('store_id', $store));
        $month = now()->subDays(30)->toDateString();
        $topics = [];
        foreach ($in()->whereNotNull('topics')->latest('written_on')->latest('id')->limit(5000)->get(['stars', 'topics']) as $r) {
            foreach ($r->topics as $t) {
                $topics[$t][self::mood($r->stars)] = ($topics[$t][self::mood($r->stars)] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach (array_intersect_key($topics, self::TOPICS) as $key => $n) {
            [$good, $bad] = [$n['good'] ?? 0, $n['bad'] ?? 0];
            $mood = match (true) {
                $bad > $good => 'bad', $good >= 2 * max(1, $bad) => 'good', default => 'mixed'
            };
            $rows[] = ['key' => $key, 'name' => self::TOPICS[$key][0], 'count' => array_sum($n), 'bad' => $bad, 'good' => $good, 'mood' => $mood, 'do' => $mood === 'good' ? 'Use it as a first point in your listing' : self::TOPICS[$key][2]];
        }
        usort($rows, fn ($a, $b) => [-$a['bad'], -$a['count']] <=> [-$b['bad'], -$b['count']]);

        return [
            'stores' => Store::whereIn('id', Review::distinct()->select('store_id'))->orderBy('name')->get(['id', 'name', 'platform']),
            'count' => $in()->count(), 'average' => ($a = $in()->avg('stars')) === null ? null : round((float) $a, 1),
            'new' => $in()->where('written_on', '>=', $month)->count(), 'new_bad' => $in()->where('written_on', '>=', $month)->where('stars', '<=', 2)->count(),
            'unanswered' => $this->open($in())->count(), 'topics' => $rows, 'unsorted' => $in()->whereNull('topics')->whereNotNull('text')->count(),
        ];
    }

    /** Unhappy buyers who wrote something and got no answer yet. */
    public function open(Builder $q): Builder
    {
        return $q->where('stars', '<=', 3)->whereNotNull('text')->whereNull('answered_at');
    }

    /** For other languages and unusual words. One credit for up to 40 reviews. */
    public function sortByAi(): int
    {
        $open = Review::whereNull('topics')->whereNotNull('text')->latest('id')->limit(self::MOST_FOR_AI)->get();
        if ($open->isEmpty()) {
            throw new UserError('Every review is sorted already.');
        }
        $list = $open->values()->map(fn ($r, $i) => ['n' => $i, 'text' => self::clean($r->text)])->all();
        $done = array_column($this->ai->run($this->prompts->reviewTopics($list, array_map(fn ($t) => $t[0], self::TOPICS)))->data['reviews'], 'topics', 'n');
        foreach ($open->values() as $i => $r) {
            // Nothing found is an answer too. It is not asked again.
            $r->update(['topics' => array_values(array_intersect(array_unique($done[$i] ?? []), array_keys(self::TOPICS)))]);
        }

        return count($open);
    }

    public function answer(Review $r): Review
    {
        if (! $r->text) {
            throw new UserError('This buyer wrote no text. There is nothing to answer.');
        }
        $product = $r->product_ref ? Product::where('store_id', $r->store_id)->where('external_id', $r->product_ref)->first() : null;
        $d = $this->ai->run($this->prompts->reviewAnswer(self::clean($r->text), $r->stars, $product->title ?? $r->title, $product->facts ?? []))->data;
        $r->update(['answer' => trim($d['body'])]);

        return $r;
    }

    /** Without addresses, links and phone numbers, before a text goes to an AI. */
    public static function clean(string $text): string
    {
        return mb_substr(preg_replace(['/[\w.+-]+@[\w-]+\.[\w.-]+/u', '#(https?://|www\.)\S+#iu', '/\+?\d[\d\s().-]{7,}\d/'], '[hidden]', $text), 0, 1500);
    }
}
