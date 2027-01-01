<?php

namespace App\Stores;

use App\Models\Store;
use App\Platform\Providers;

/** Every place to sell, and what this app may do there. Nothing is assumed: what is not listed is not possible. */
class Markets
{
    /** Key => name, where sellers work there, group, usual currency. These start with files. */
    public const REPORTS = [
        'amazon' => ['Amazon', 'Seller Central', 'india', 'INR'],
        'flipkart' => ['Flipkart', 'Flipkart Seller Hub', 'india', 'INR'],
        'meesho' => ['Meesho', 'Meesho Supplier Panel', 'india', 'INR'],
        'shopsy' => ['Shopsy', 'Flipkart Seller Hub', 'india', 'INR'],
        'snapdeal' => ['Snapdeal', 'Snapdeal Seller Panel', 'india', 'INR'],
        'myntra' => ['Myntra', 'Myntra Partner Portal', 'india', 'INR'],
        'ajio' => ['AJIO', 'AJIO seller portal', 'india', 'INR'],
        'tatacliq' => ['Tata CLiQ', 'Tata CLiQ seller portal', 'india', 'INR'],
        'nykaa' => ['Nykaa', 'Nykaa seller portal', 'india', 'INR'],
        'jiomart' => ['JioMart', 'JioMart seller portal', 'india', 'INR'],
        'ondc' => ['ONDC', 'the seller app you use for ONDC', 'india', 'INR'],
        'blinkit' => ['Blinkit', 'Blinkit partner portal', 'quick', 'INR'],
        'zepto' => ['Zepto', 'Zepto brand portal', 'quick', 'INR'],
        'instamart' => ['Instamart', 'Instamart partner portal', 'quick', 'INR'],
        'ebay' => ['eBay', 'eBay Seller Hub', 'world', 'USD'],
        'walmart' => ['Walmart', 'Walmart Seller Center', 'world', 'USD'],
        'other' => ['Another marketplace', 'its seller pages', 'world', 'INR'],
    ];

    /** What can be read or changed, in the order of the table. */
    public const ACTIONS = ['products' => 'Read products', 'orders' => 'Read orders', 'views' => 'Read views and clicks', 'texts' => 'Change texts', 'prices' => 'Change prices', 'refund' => 'Refund or cancel an order'];

    /** Live connections. yes: by itself. approval: you see it first. file: by upload or download. no: not possible. */
    private const LIVE = [
        'shopify' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'approval', 'prices' => 'approval'],
        'woocommerce' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'approval', 'prices' => 'approval'],
        'etsy' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'approval'],
        'alibaba' => ['products' => 'yes', 'texts' => 'approval'],
        'amazon' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'approval', 'prices' => 'approval'],
        'flipkart' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'file', 'prices' => 'approval'],
        'ebay' => ['products' => 'yes', 'orders' => 'yes', 'texts' => 'approval', 'prices' => 'approval'],
    ];

    private const FILE = ['products' => 'file', 'orders' => 'file', 'views' => 'file', 'texts' => 'file', 'prices' => 'no', 'refund' => 'no'];

    public static function name(string $key): string
    {
        return self::REPORTS[$key][0] ?? Providers::name($key);
    }

    /** @return list<string> Live connections where this works without files */
    public static function with(string $action): array
    {
        return array_keys(array_filter(self::LIVE, fn ($can) => in_array($can[$action] ?? 'no', ['yes', 'approval'], true)));
    }

    /** Whether an approved text or price goes to this shop by itself. */
    public static function takes(Store $store, string $action): bool
    {
        return $store->mode === 'live' && in_array($store->platform, self::with($action), true);
    }

    /** @return array<string, string> Action => yes, approval, file or no */
    public static function can(string $key, bool $live): array
    {
        $none = array_fill_keys(array_keys(self::ACTIONS), 'no');
        if (! $live) {
            return isset(self::REPORTS[$key]) ? self::FILE : $none;
        }

        return [...$none, ...(isset(self::REPORTS[$key]) ? ['views' => 'file'] : []), ...(self::LIVE[$key] ?? [])];
    }
}
