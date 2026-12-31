<?php

namespace App\Catalog;

use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * What stays of a price after cost, fees, shipping and tax. Plain arithmetic for the owner to decide with:
 * nothing here changes a price in a shop, and no figure goes to an AI.
 */
class Prices
{
    /** Shares are percent. Fixed fee and shipping are per piece, in "currency". Tax is part of the selling price. */
    public const RULES = ['currency' => 'INR', 'tax' => 0, 'fee_percent' => 0, 'fee_fixed' => 0, 'shipping' => 0, 'margin' => 20];

    private const DISCOUNTS = [10, 20, 30];

    public static function rules(Tenant $tenant): array
    {
        return [...self::RULES, ...($tenant->pricing ?? [])];
    }

    /** Null when something needed is unknown. */
    public static function check(Product $p, array $r): ?array
    {
        if ($p->unit_cost === null || (float) $p->price <= 0 || $p->currency !== $r['currency']) {
            return null;
        }
        [$price, $cost] = [(float) $p->price, (float) $p->unit_cost];
        $now = self::left($price, $cost, $r);
        $discounts = array_map(function ($percent) use ($price, $cost, $r, $now) {
            $new = round($price * (1 - $percent / 100), 2);
            $left = self::left($new, $cost, $r);

            // How many more pieces bring the same money as today.
            return ['percent' => $percent, 'price' => $new, 'left' => round($left, 2), 'more' => $now > 0 && $left > 0 ? (int) ceil(round(100 * ($now / $left - 1), 6)) : null];
        }, self::DISCOUNTS);

        return ['left' => round($now, 2), 'margin' => round(100 * $now / ($price / (1 + $r['tax'] / 100)), 1), 'lowest' => self::price($cost, $r, 0), 'wanted' => self::price($cost, $r, $r['margin']), 'discounts' => $discounts];
    }

    /** Products with the margin as "margin", the weakest first. Those without a known cost come last. */
    public static function list(array $r): Builder
    {
        // Checked numbers, written into the SQL because databases disagree about the type of a bound value.
        $n = fn (float $v) => sprintf('%.6F', $v);
        $fixed = $n($r['fee_fixed'] + $r['shipping']);
        $margin = "CASE WHEN unit_cost IS NOT NULL AND price > 0 AND currency = ? THEN 100.0 * (1.0 - {$n(1 + $r['tax'] / 100)} * ({$n($r['fee_percent'] / 100)} + (unit_cost + {$fixed}) * 1.0 / price)) END";
        $inner = Product::where('status', 'active')->select(['id', 'tenant_id', 'store_id', 'title', 'sku', 'price', 'currency', 'unit_cost', 'stock'])->selectRaw("{$margin} as margin", [$r['currency']]);

        return Product::fromSub($inner, 'products')->orderByRaw('CASE WHEN margin IS NULL THEN 1 ELSE 0 END')->orderBy('margin')->orderBy('id');
    }

    /** What stays of one piece. */
    private static function left(float $price, float $cost, array $r): float
    {
        return $price / (1 + $r['tax'] / 100) - $price * $r['fee_percent'] / 100 - $r['fee_fixed'] - $r['shipping'] - $cost;
    }

    /** The price at which this share stays, rounded up. Null when fees and tax eat every price. */
    private static function price(float $cost, array $r, float $margin): ?float
    {
        $share = (1 - $margin / 100) / (1 + $r['tax'] / 100) - $r['fee_percent'] / 100;

        return $share > 0.0001 ? ceil(round(100 * ($cost + $r['fee_fixed'] + $r['shipping']) / $share, 4)) / 100 : null;
    }
}
