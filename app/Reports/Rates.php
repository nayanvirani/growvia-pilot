<?php

namespace App\Reports;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Exchange rates of the European Central Bank, read once a day. They are made for information, so sums
 * built with them are always shown as about, next to the exact sums.
 */
class Rates
{
    private const URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';

    private const KEY = 'exchange-rates';

    /** Currencies the bank leaves out, but whose own central banks keep them at a fixed rate to the US dollar. */
    private const FIXED = ['AED' => 3.6725, 'SAR' => 3.75, 'QAR' => 3.64, 'OMR' => 0.3845, 'BHD' => 0.376];

    /** Older ones could be far off. */
    private const DAYS = 10;

    public static function refresh(): void
    {
        if (! Cache::add(self::KEY.':asked', 1, now()->addHours(6))) {
            return;
        }
        $response = Http::timeout(15)->connectTimeout(5)->get(self::URL);
        if (! $response->successful() || ! preg_match("/time='(\d{4}-\d\d-\d\d)'/", $response->body(), $day)) {
            return; // The ones from yesterday still do.
        }
        preg_match_all("/currency='([A-Z]{3})' rate='([\d.]+)'/", $response->body(), $m);
        $rates = array_filter(array_map('floatval', array_combine($m[1], $m[2])), fn ($r) => $r > 0);
        if (isset($rates['USD'], $rates['INR'])) {
            Cache::forever(self::KEY, ['day' => $day[1], 'rates' => ['EUR' => 1.0] + $rates + array_map(fn ($r) => $r * $rates['USD'], self::FIXED)]);
        }
    }

    /** @return array{day: string, rates: array<string, float>}|null Units of each currency for one euro */
    public static function now(): ?array
    {
        $r = Cache::get(self::KEY);

        return $r && $r['day'] >= now()->subDays(self::DAYS)->toDateString() ? $r : null;
    }

    /**
     * Adds the lines of a sales report up in one currency, with the rates of today.
     *
     * @param  list<array{currency: string, orders: int, total: float, earlier: float, earlier_orders: int, points: list<float>}>  $lines
     */
    public static function together(array $lines, ?string $in): ?array
    {
        $lines = array_values(array_filter($lines, fn ($l) => $l['orders'] || $l['earlier_orders']));
        $now = self::now();
        if (count($lines) < 2 || ! $now) {
            return null;
        }
        $rates = $now['rates'];
        $known = array_filter($lines, fn ($l) => isset($rates[$l['currency']]));
        $choices = array_values(array_unique(array_column($known, 'currency')));
        $in = in_array($in, $choices, true) ? $in : ($choices[0] ?? null);
        if (count($known) < 2) {
            return null;
        }
        $sum = fn (callable $of) => round(array_sum(array_map(fn ($l) => $of($l) * $rates[$in] / $rates[$l['currency']], $known)), 2);

        return [
            'currency' => $in, 'choices' => $choices, 'day' => $now['day'], 'orders' => array_sum(array_column($known, 'orders')), 'total' => $sum(fn ($l) => $l['total']), 'earlier' => $sum(fn ($l) => $l['earlier']),
            'points' => array_map(fn ($i) => $sum(fn ($l) => $l['points'][$i]), array_keys(reset($known)['points'])),
            'left_out' => array_values(array_diff(array_column($lines, 'currency'), $choices)),
        ];
    }
}
