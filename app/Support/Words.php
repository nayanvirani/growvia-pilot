<?php

namespace App\Support;

/** Compares short names by their words: “Table runner 180 cm” and “runner, table, 180cm”. */
class Words
{
    private const EMPTY = ['the', 'and', 'for', 'with', 'from', 'set', 'of', 'in', 'on', 'to', 'buy', 'online', 'price', 'best', 'near', 'me', 'cheap', 'india', 'shop', 'cm', 'inch', 'der', 'die', 'das', 'und', 'mit', 'für'];

    /** @return list<string> Singular where that is a simple “s” */
    public static function of(string $name): array
    {
        $name = preg_replace('/(\d)\s*(cm|mm|inch|in|m|ml|kg|g)\b/u', '$1', mb_strtolower($name));
        $words = array_filter(preg_split('/[^\p{L}\p{N}\p{M}]+/u', $name), fn ($w) => $w !== '' && ! in_array($w, self::EMPTY, true) && (mb_strlen($w) > 2 || ctype_digit($w)));

        return array_values(array_unique(array_map(fn ($w) => mb_strlen($w) > 4 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w, $words)));
    }

    /** Which share of the wanted words the other name has, 0 to 1. @param list<string> $wanted @param list<string> $other */
    public static function share(array $wanted, array $other): float
    {
        return $wanted ? count(array_intersect($wanted, $other)) / count($wanted) : 0.0;
    }
}
