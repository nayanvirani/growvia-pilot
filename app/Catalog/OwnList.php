<?php

namespace App\Catalog;

use App\Billing\PlanLimits;
use App\Models\Store;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Products that do not come from a connected shop: an uploaded file, or names somebody typed in. */
class OwnList
{
    public const TYPED = 'My products';

    private const MOST = 200;

    public function __construct(private Catalog $catalog, private PlanLimits $limits) {}

    /** The code of a product without one. Names that have no Latin letters still get a code of their own. */
    public static function code(string $title, ?string $sku = null): string
    {
        return mb_substr($sku ?: (preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $title) ? '' : Str::slug($title)) ?: 'p-'.md5(mb_strtolower(trim($title))), 0, 250);
    }

    /**
     * One product per line: its name, then if known its price and a few words about it.
     *
     * @return array<string, array> by code
     */
    public static function parse(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text))));
        if (count($lines) > self::MOST) {
            throw new UserError('Enter at most '.self::MOST.' products at a time, or upload a file.');
        }
        $products = [];
        foreach ($lines as $line) {
            $money = '(?:₹|Rs\.?|INR|\$|€|£)?\s*(\d{1,3}(?:,\d{2,3})+(?:\.\d{1,2})?|\d{1,9}(?:\.\d{1,2})?)\s*(?:₹|\/-|Rs\.?|INR|\$|€|£)?';
            preg_match('/^(.+?)\s*[,;|\t]\s*'.$money.'(?:\s*[,;|\t]\s*(.+))?$/iu', $line, $m);
            $title = mb_substr(trim($m[1] ?? $line, " \t,;|"), 0, 250);
            if ($title === '') {
                continue;
            }
            $code = self::code($title);
            $products[$code] = array_filter(['external_id' => $code, 'title' => $title, 'price' => str_replace(',', '', $m[2] ?? ''), 'description' => trim($m[3] ?? '')], fn ($v) => $v !== '');
        }

        return $products;
    }

    /** @param array<string, array> $products by code. What is not given stays as it is known. */
    public function save(string $name, ?string $currency, array $products): int
    {
        if (! $products) {
            return 0;
        }
        $store = Store::where('platform', 'csv')->where('name', $name)->where('status', 'connected')->first()
            ?? $this->limits->within('stores', fn () => Store::create(['platform' => 'csv', 'mode' => 'file', 'name' => $name, 'currency' => $currency ?? 'INR', 'status' => 'connected']));
        DB::transaction(function () use ($store, $products) {
            foreach (array_chunk(array_values($products), 200) as $chunk) {
                $this->catalog->saveProducts($store, $chunk, quiet: true);
            }
            $store->update(['last_synced_at' => now()]);
        });
        Audit::log('products.imported', $store->name, ['products' => count($products)]);

        return count($products);
    }
}
