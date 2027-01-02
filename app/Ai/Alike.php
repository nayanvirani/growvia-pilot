<?php

namespace App\Ai;

use App\Models\ContentItem;

/** Finds an earlier text that says almost the same. Counts words, so it costs nothing and sends nothing away. */
class Alike
{
    /** Part of the word groups that both texts share. */
    private const SAME = 0.7;

    /** Shorter texts are alike by chance. */
    private const FEWEST_WORDS = 12;

    private const LOOK_AT = 300;

    public const STARTS = 'Almost the same as';

    public static function warning(ContentItem $item): ?string
    {
        // Messages to companies are meant to be alike, and a text for a marketplace repeats its listing.
        if (in_array($item->type, ['outreach', 'market_listing', 'translated_listing'], true) || ! $new = self::groups("{$item->title} {$item->body}")) {
            return null;
        }
        $family = array_filter([$item->parent_id, $item->id]);
        $old = ContentItem::where('type', $item->type)->whereNotIn('status', ['rejected'])->whereNotIn('id', $family)
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereNotIn('parent_id', $family))
            // A new listing replaces the old one of the same product, so only other products matter.
            ->when($item->type === 'listing', fn ($q) => $q->where('product_id', '!=', $item->product_id ?? 0))
            ->latest('id')->limit(self::LOOK_AT)->get(['id', 'title', 'body', 'created_at']);
        foreach ($old as $o) {
            if (($part = self::share($new, self::groups("{$o->title} {$o->body}"))) >= self::SAME) {
                return self::STARTS." “{$o->title}” from {$o->created_at->format('j M Y')} (".(int) round(100 * $part).'% alike). Change it, so that buyers and Google see something new.';
            }
        }

        return null;
    }

    private static function share(array $a, array $b): float
    {
        return $a && $b ? count(array_intersect_key($a, $b)) / count($a + $b) : 0.0;
    }

    /** Three words in a row, as keys. @return array<string, true> */
    private static function groups(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower(strip_tags($text)), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        for ($i = 0, $n = count($words) >= self::FEWEST_WORDS ? count($words) - 2 : 0; $i < $n; $i++) {
            $out["{$words[$i]} {$words[$i + 1]} {$words[$i + 2]}"] = true;
        }

        return $out;
    }
}
