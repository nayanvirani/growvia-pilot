<?php

namespace App\Growth;

/** Finds numbers in an answer that are not in the figures it was made from. */
class Numbers
{
    /** Counting words up to here ("the 3 best") and years are never worth a warning. */
    private const SMALL = 10;

    /** @return list<string> As they are written in the text */
    public static function unknown(string $text, array $data): array
    {
        $known = self::find(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $bad = [];
        foreach (self::find($text) as $written => $value) {
            $year = $value >= 2000 && $value <= 2100 && floor($value) === $value && ! str_contains((string) $written, ',');
            if ($value <= self::SMALL || $year || array_any($known, fn ($k) => abs($k - $value) < 0.5 || ($value >= 100 && abs($k - $value) <= 0.005 * $value))) {
                continue;
            }
            $bad[] = (string) $written;
        }

        return $bad;
    }

    /** @return array<string, float> */
    private static function find(string $text): array
    {
        preg_match_all('/\d+(?:,\d+)*(?:\.\d+)?/', $text, $m);

        return array_combine($m[0], array_map(fn ($n) => (float) str_replace(',', '', $n), $m[0]));
    }
}
