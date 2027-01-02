<?php

namespace App\Catalog;

use App\Models\ContentItem;
use App\Models\Product;

/** What people confirmed or denied about a product, so the AI asks each question only once. */
class Facts
{
    private const MOST = 40;

    /** Remembers the answers given to one text. The newest answer wins. */
    public static function learn(ContentItem $item): void
    {
        $answers = array_filter($item->questions ?? [], fn ($q) => $q['answer'] !== null && ! in_array($q['kind'] ?? null, ['picture', 'film'], true));
        if (! $answers || ! $product = $item->product) {
            return;
        }
        $said = fn (string $answer) => array_column(array_filter($answers, fn ($q) => $q['answer'] === $answer), 'text');
        self::save($product, [...self::without($product->facts, $said('no')), ...$said('yes')], [...self::without($product->not_true, $said('yes')), ...$said('no')]);
    }

    public static function save(Product $product, array $facts, array $notTrue): void
    {
        $product->update(['facts' => self::clean($facts), 'not_true' => self::clean($notTrue)]);
    }

    /** Leaves out what is already confirmed. @return list<string> */
    public static function without(?array $list, ?array $known): array
    {
        $keys = array_map(self::key(...), $known ?? []);

        return array_values(array_filter($list ?? [], fn ($f) => ! in_array(self::key($f), $keys, true)));
    }

    /** One line each, no repeats, and the newest when there are too many. */
    private static function clean(array $list): ?array
    {
        $list = array_filter(array_map(fn ($f) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $f)), 0, 300), $list), fn ($f) => $f !== '');
        $unique = array_combine(array_map(self::key(...), $list), $list);

        return array_slice(array_values($unique), -self::MOST) ?: null;
    }

    private static function key(string $fact): string
    {
        return mb_strtolower(rtrim(trim($fact), '.'));
    }
}
