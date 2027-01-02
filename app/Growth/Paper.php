<?php

namespace App\Growth;

use Carbon\CarbonImmutable;

/**
 * Finds supplier, dates, lines and sums in the text of an invoice or an offer. Fixed rules on this server: what the
 * owner pays never goes to an AI. Everything that does not add up is named, and a person checks it before it is used.
 */
class Paper
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const DATE = '(\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[.\/-]\d{1,2}[.\/-](?:\d{4}|\d{2})|\d{1,2}(?:st|nd|rd|th)?[ -](?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?,?[ -]\d{2,4}|(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.? \d{1,2},? \d{4})';

    private const SIGNS = ['₹' => 'INR', 'Rs' => 'INR', 'INR' => 'INR', '€' => 'EUR', 'EUR' => 'EUR', '£' => 'GBP', 'GBP' => 'GBP', 'USD' => 'USD', '$' => 'USD', 'AED' => 'AED'];

    private const MOST = 100;

    /** @return array{supplier: ?string, number: ?string, currency: string, tax: ?float, total: ?float, dated_on: ?string, due_on: ?string, lines: list<array>, doubts: list<string>} */
    public static function read(string $text, string $currency): array
    {
        $rows = array_values(array_filter(array_map(fn ($r) => trim(str_replace("\u{a0}", ' ', $r)), preg_split('/\R|\f/u', mb_scrub($text))), fn ($r) => $r !== ''));
        foreach (self::SIGNS as $sign => $code) {
            if (preg_match('/(?<![A-Za-z])'.preg_quote($sign, '/').'(?![A-Za-z])/u', $text)) {
                $currency = $code;
                break;
            }
        }
        $doubts = [];
        $day = function (string $words) use ($text, &$doubts): array {
            if (! preg_match('/(?:'.$words.')[^\n\d]{0,25}'.self::DATE.'/iu', $text, $m)) {
                return [null, false];
            }

            return self::date($m[1]);
        };
        [$dated, $vague] = $day('invoice date|date of issue|dated|quotation date|offer date|bill date|(?<!due )(?<!delivery )\bdate');
        [$due, $vagueDue] = $day('due date|payment due|pay by|due on|payable by|\bdue');
        if ($vague) {
            $doubts[] = 'dated_on';
        }
        if ($vagueDue) {
            $doubts[] = 'due_on';
        }
        $number = preg_match('/(?:invoice|bill|quotation|offer|estimate)\h*(?:no|number|nr|#)?\h*[.:#]*\h*([A-Z0-9][A-Z0-9\/_-]*\d[A-Z0-9\/_-]*)/iu', $text, $m) && ! preg_match('/^\d{1,2}[\/-]\d{1,2}[\/-]/', $m[1]) ? mb_substr($m[1], 0, 60) : null;

        $lines = [];
        $tax = $total = $sub = null;
        $taxes = [];
        foreach ($rows as $r) {
            $n = self::numbers($r);
            if (preg_match('/^(?:sub\s?-?total|net (?:amount|total)|taxable (?:value|amount)|total before tax)\b/iu', $r)) {
                $sub = $n ? end($n)['value'] : $sub;
            } elseif (preg_match('/^(?:total (?:tax|gst|vat)|(?:c|s|i|ut)?gst\b|vat\b|tax\b|sales tax)/iu', $r)) {
                $last = $n ? end($n) : null;
                if ($last && ! $last['percent']) {
                    preg_match('/^total/i', $r) ? $tax = $last['value'] : $taxes[] = $last['value'];
                }
            } elseif (preg_match('/^(?:grand total|total (?:amount|due|payable)|amount due|balance due|invoice total|net payable|total)\b/iu', $r)) {
                $total = $n ? max($total ?? 0, end($n)['value']) : $total;
            } elseif (count($lines) < self::MOST && $line = self::line($r, self::numbers($r, false)) ?? self::line($r, $n)) {
                $lines[] = $line;
            }
        }
        $tax ??= $taxes ? round(array_sum($taxes), 2) : null;
        $sum = round(array_sum(array_column($lines, 'total')), 2);
        // Prices may already contain the tax, and delivery or rounding may be on a line of its own.
        if ($total !== null && ! array_any([$sum, $sum + ($tax ?? 0)], fn ($v) => abs($v - $total) <= 1)) {
            $doubts[] = 'total';
        }
        if ($sub !== null && abs($sub - $sum) > 1) {
            $doubts[] = 'lines';
        }
        $supplier = self::supplier($rows);
        foreach (['supplier' => $supplier, 'dated_on' => $dated, 'total' => $total] as $key => $v) {
            if ($v === null) {
                $doubts[] = $key;
            }
        }

        return ['supplier' => $supplier, 'number' => $number, 'currency' => $currency, 'tax' => $tax, 'total' => $total, 'dated_on' => $dated, 'due_on' => $due, 'lines' => $lines, 'doubts' => array_values(array_unique($doubts))];
    }

    /** A space may stand between thousands or between two columns. @return list<array{value: float, percent: bool, at: int}> */
    private static function numbers(string $row, bool $spaces = true): array
    {
        preg_match_all('/(?<![\w.,\/-])(?:₹|Rs\.?|INR|€|£|\$)?\s?(\d{1,3}(?:[,.\''.($spaces ? ' ' : '').']\d{2,3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,3})?)(\s?%)?(?![\w\/-]|[.,]\d)/u', $row, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        return array_map(fn ($x) => ['value' => self::number($x[1][0]), 'percent' => isset($x[2]) && trim($x[2][0]) === '%', 'at' => $x[0][1]], $m);
    }

    /** 1,23,456.50 and 1.234,50 both occur on invoices. */
    public static function number(string $n): float
    {
        $n = str_replace([' ', "'"], '', $n);
        $cut = max((int) strrpos($n, ','), (int) strrpos($n, '.'));
        if ($cut && strlen($n) - $cut - 1 !== 3) { // Three digits after the last mark are thousands.
            return (float) (preg_replace('/[.,]/', '', substr($n, 0, $cut)).'.'.substr($n, $cut + 1));
        }

        return (float) preg_replace('/[.,]/', '', $n);
    }

    /** A line counts only when pieces times price gives the amount. So no phone number becomes a product. */
    private static function line(string $row, array $numbers): ?array
    {
        $v = array_values(array_filter($numbers, fn ($n) => ! $n['percent'] && $n['value'] > 0));
        for ($t = count($v) - 1; $t >= 2; $t--) {
            for ($p = $t - 1; $p >= 1; $p--) {
                for ($q = $p - 1; $q >= 0; $q--) {
                    [$pieces, $price, $total] = [$v[$q]['value'], $v[$p]['value'], $v[$t]['value']];
                    if (abs($pieces * $price - $total) > max(0.02, $total * 0.0005)) {
                        continue;
                    }
                    $name = trim(preg_replace(['/^\s*\d{1,3}[.)]?\s+(?=\pL)/u', '/\s{2,}.*$/u', '/[\s|:;,-]+$/u'], '', substr($row, 0, $v[$q]['at'])));
                    if (mb_strlen($name) >= 2 && preg_match('/\pL{2}/u', $name)) {
                        return ['name' => mb_substr($name, 0, 200), 'quantity' => $pieces, 'price' => $price, 'total' => $total, 'product_id' => null];
                    }
                }
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: bool} The day, and whether day and month could be the other way round */
    public static function date(string $s): array
    {
        $s = mb_strtolower(trim($s));
        $vague = false;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{2,4})$/', $s, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($mo > 12) {
                [$d, $mo] = [$mo, $d];
            } elseif ($d <= 12 && $d !== $mo && ! str_contains($s, '.')) {
                $vague = true;
            }
        } elseif (preg_match('/([a-z]{3})/', preg_replace('/(?<=\d)(st|nd|rd|th)/', '', $s), $w) && isset(self::MONTHS[$w[1]]) && preg_match_all('/\d+/', $s, $m) && count($m[0]) >= 2) {
            [$d, $mo, $y] = [(int) $m[0][0], self::MONTHS[$w[1]], (int) $m[0][1]];
        } else {
            return [null, false];
        }
        $y += $y < 100 ? 2000 : 0;

        return checkdate($mo, $d, $y) && $y > 2000 && $y < 2100 ? [CarbonImmutable::create($y, $mo, $d)->toDateString(), $vague] : [null, false];
    }

    private static function supplier(array $rows): ?string
    {
        foreach (array_slice($rows, 0, 25) as $r) {
            if (preg_match('/^(?:from|supplier|seller|sold by|vendor)\s*:\s*(.{2,})/iu', $r, $m)) {
                return mb_substr(preg_replace('/\s{2,}.*$/u', '', $m[1]), 0, 150);
            }
        }
        // Otherwise the head of the paper is the one who sent it.
        foreach (array_slice($rows, 0, 8) as $r) {
            $r = preg_replace('/\s{2,}.*$/u', '', $r);
            if (preg_match('/\pL{3}/u', $r) && ! preg_match('/^(?:tax |proforma )?(?:invoice|bill|quotation|offer|estimate|original|page|date|to\b|gst|phone|e-?mail)/iu', $r) && ! preg_match('/\d{4,}/', $r)) {
                return mb_substr($r, 0, 150);
            }
        }

        return null;
    }
}
