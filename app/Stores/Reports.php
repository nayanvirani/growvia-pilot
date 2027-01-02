<?php

namespace App\Stores;

use App\Billing\PlanLimits;
use App\Catalog\Catalog;
use App\Catalog\OwnList;
use App\Models\CampaignMetric;
use App\Models\ListingFigure;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\ReportUpload;
use App\Models\Review;
use App\Models\Store;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\Sheet;
use App\Support\UserError;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Files that a seller downloads from a marketplace: recognises the columns, checks every row and saves the good ones.
 * Names, addresses and phone numbers of buyers have no field here, so they are never saved.
 */
class Reports
{
    public const MOST = 10000;

    /**
     * Field => [name, needed, headings that mean it]. The first heading found wins.
     * Needed: 1 always, or the same letter for fields of which one is enough.
     */
    public const KINDS = [
        'orders' => ['name' => 'Orders and payments', 'fields' => [
            'order' => ['Order number', 1, ['order id', 'order number', 'order no', 'amazon order id', 'sub order no', 'suborder no', 'sub order number', 'order release id', 'purchase order id', 'order item id', 'order']],
            'code' => ['Your product code', 'a', ['sku', 'seller sku', 'seller sku code', 'supplier sku', 'merchant sku', 'sku id', 'sku code', 'custom label', 'style id', 'product code', 'item code', 'fsn', 'asin', 'product id', 'listing id', 'item id', 'item number']],
            'title' => ['Product name', 'a', ['product name', 'product title', 'item name', 'item title', 'title', 'product', 'product description', 'item description', 'description']],
            'quantity' => ['Pieces', 0, ['quantity', 'qty', 'item quantity', 'quantity purchased', 'quantity shipped', 'units', 'units sold', 'pieces']],
            'total' => ['Amount paid', 1, ['final sale amount', 'item price', 'selling price', 'sale amount', 'order amount', 'invoice amount', 'final invoice amount', 'order value', 'total price', 'sold for', 'gmv', 'total amount', 'total', 'amount', 'price', 'supplier discounted price', 'supplier listed price', 'mrp']],
            'discount' => ['Discount you gave', 0, ['seller discount', 'seller discount amount', 'item promotion discount', 'promotion discount', 'discount amount', 'total discount', 'discount', 'coupon amount', 'item discount']],
            'fee' => ['Marketplace fee', 0, ['total marketplace fee', 'marketplace fee', 'commission', 'commission fee', 'selling fees', 'referral fee', 'platform fee', 'fees', 'fee']],
            'delivery' => ['Delivery charged to you', 0, ['shipping fee', 'shipping charge', 'forward shipping fee', 'delivery charge', 'delivery fee', 'logistics fee', 'fba fees', 'shipping cost']],
            'date' => ['Day of the order', 1, ['order date', 'purchase date', 'ordered on', 'order created on', 'order created date', 'created on', 'created at', 'sale date', 'payments date', 'date']],
            'send_by' => ['Must be sent by', 0, ['ship by date', 'latest ship date', 'dispatch by date', 'dispatch by', 'sla', 'expected ship date', 'must ship by']],
            'sent_at' => ['Sent on', 0, ['dispatched date', 'dispatch date', 'shipped date', 'shipped on', 'ship date', 'shipment date', 'dispatched on', 'date shipped']],
            'arrive_by' => ['Must arrive by', 0, ['latest delivery date', 'deliver by date', 'promised delivery date', 'estimated delivery date', 'expected delivery date']],
            'arrived_at' => ['Arrived on', 0, ['delivered date', 'delivered on', 'actual delivery date', 'delivery date', 'date delivered']],
            'status' => ['State of the order', 0, ['order status', 'order item status', 'item status', 'order state', 'sub order status', 'reason for credit entry', 'status']],
            'reason' => ['Reason for return', 0, ['return reason', 'reason for return', 'return sub reason', 'return type']],
        ]],
        'products' => ['name' => 'Products and stock', 'fields' => [
            'code' => ['Your product code', 'a', ['seller sku', 'seller sku id', 'sku', 'supplier sku', 'merchant sku', 'sku id', 'sku code', 'custom label', 'style id', 'product code', 'item code', 'fsn', 'asin', 'asin1', 'product id', 'listing id', 'item number']],
            'title' => ['Product name', 'a', ['item name', 'product title', 'product name', 'title', 'item title', 'name', 'product']],
            'price' => ['Price', 0, ['your selling price', 'selling price', 'your price', 'price', 'current price', 'start price', 'listing price', 'mrp']],
            'stock' => ['Pieces in stock', 0, ['quantity', 'stock', 'available quantity', 'available stock', 'your stock count', 'system stock count', 'inventory', 'stock count', 'qty']],
            'description' => ['Description', 0, ['item description', 'product description', 'description', 'long description']],
            'url' => ['Web address', 0, ['product url', 'url', 'link', 'listing url']],
            'image' => ['Picture address', 0, ['main image url', 'image url', 'image', 'image 1', 'main image']],
        ]],
        'returns' => ['name' => 'Returns', 'fields' => [
            'order' => ['Order number', 1, ['order id', 'order number', 'order no', 'amazon order id', 'sub order no', 'suborder no', 'suborder number', 'order release id', 'order item id', 'order']],
            'code' => ['Your product code', 'a', ['sku', 'seller sku', 'supplier sku', 'merchant sku', 'sku id', 'style id', 'product code', 'item code', 'fsn', 'asin', 'product id', 'item number']],
            'title' => ['Product name', 'a', ['product name', 'product title', 'item name', 'title', 'product', 'item title']],
            'quantity' => ['Pieces', 0, ['quantity', 'qty', 'return quantity', 'returned quantity', 'units']],
            'reason' => ['Reason', 0, ['detailed return reason', 'return reason', 'reason for return', 'return sub reason', 'sub reason', 'reason', 'return type', 'type of return']],
            'amount' => ['Money given back', 0, ['refund amount', 'refunded amount', 'return amount', 'amount', 'refund']],
            'date' => ['Day of the return', 1, ['return date', 'return requested date', 'return approval date', 'return created date', 'return request date', 'returned on', 'return delivery date', 'date']],
        ]],
        'figures' => ['name' => 'Views and clicks of products', 'fields' => [
            'code' => ['Your product code', 'a', ['sku', 'seller sku', 'sku id', 'supplier sku', 'child asin', 'asin', 'fsn', 'style id', 'product id', 'item number']],
            'title' => ['Product name', 'a', ['product name', 'product title', 'title', 'item title', 'item name', 'product']],
            'shown' => ['How often shown', 'b', ['impressions', 'total impressions', 'product impressions', 'product views', 'shown', 'views']],
            'opened' => ['How often opened', 'b', ['page views', 'page views total', 'product page views', 'sessions', 'sessions total', 'clicks', 'product clicks', 'opened']],
            'bought' => ['Pieces or orders sold', 0, ['units ordered', 'sales', 'orders', 'units sold', 'converted units', 'order count', 'quantity sold', 'bought']],
        ]],
        'words' => ['name' => 'Words buyers search for', 'fields' => [
            'word' => ['Search word', 1, ['customer search term', 'search query', 'search term', 'query', 'keyword', 'search keyword', 'word']],
            'shown' => ['How often shown', 'b', ['impressions', 'views', 'total impressions', 'impressions total count', 'shown']],
            'opened' => ['Your clicks', 'b', ['clicks', 'clicks total count', 'clicks brand count', 'opened']],
            'bought' => ['Your orders', 0, ['orders', 'purchases', '7 day total orders', 'total orders', 'converted units', 'units sold', 'bought']],
        ]],
        'reviews' => ['name' => 'Reviews', 'fields' => [
            'review' => ['Number of the review', 0, ['review id', 'review number', 'id']],
            'code' => ['Your product code', 0, ['sku', 'seller sku', 'sku id', 'style id', 'asin', 'fsn', 'product id', 'item number']],
            'title' => ['Product name', 0, ['product name', 'product title', 'item name', 'product', 'item title']],
            'stars' => ['Stars, 1 to 5', 'a', ['rating', 'star rating', 'stars', 'review rating', 'overall rating']],
            'text' => ['What the buyer wrote', 'a', ['review text', 'review body', 'review', 'review description', 'comment', 'comments', 'feedback', 'message', 'text']],
            'date' => ['Day', 0, ['review date', 'date', 'created at', 'created on', 'submitted on']],
        ]],
        'ads' => ['name' => 'Ads and what they brought', 'fields' => [
            'campaign' => ['Campaign', 1, ['campaign name', 'campaign', 'campaign title', 'ad campaign', 'catalog campaign name', 'campaign id']],
            'spend' => ['Spent', 1, ['ad spend', 'total ad spend', 'total cost', 'spend', 'cost', 'budget spent', 'amount spent', 'total spend', 'spends']],
            'sales' => ['Sales from ads', 0, ['7 day total sales', '14 day total sales', 'total revenue', 'total revenue rs', 'ad revenue', 'direct revenue', 'attributed sales', 'sales from ads', 'revenue', 'sales', 'gmv']],
            'bought' => ['Orders or pieces from ads', 0, ['7 day total orders', '14 day total orders', 'purchases', 'total converted units', 'converted units', 'units sold', 'orders', 'conversions', 'bought']],
            'opened' => ['Clicks', 0, ['clicks', 'total clicks', 'ad clicks', 'opened']],
            'shown' => ['How often shown', 0, ['impressions', 'total impressions', 'ad impressions', 'views', 'shown']],
            'date' => ['Day', 0, ['date', 'day', 'report date']],
        ]],
    ];

    /** Longer reports cannot stand next to the 30 days of the other ads. */
    private const ADS_DAYS = 31;

    private const EMPTY = ['', '-', '--', 'na', 'n/a', 'none', 'null', 'nil', 'not applicable'];

    public function __construct(private Catalog $catalog, private PlanLimits $limits) {}

    /** What the file holds and what each column probably means. */
    public function open(UploadedFile $file, string $platform, string $kind): array
    {
        [$head, $rows] = $this->table($file, $kind);

        return [
            'columns' => array_map(fn ($name, $i) => ['name' => mb_substr($name, 0, 120) ?: 'Column '.($i + 1), 'example' => mb_substr((string) (array_find($rows, fn ($r) => ($r[$i] ?? '') !== '')[$i] ?? ''), 0, 80)], $head, array_keys($head)),
            'match' => $this->match($head, $platform, $kind), 'rows' => count($rows),
        ];
    }

    /**
     * Reads every row with the chosen meanings. Nothing is saved.
     *
     * @param  array<string, int|null>  $match  Field => number of the column
     */
    public function check(UploadedFile $file, string $kind, array $match, string $currency, string $tz): array
    {
        [$head, $rows, $first] = $this->table($file, $kind);
        $fields = self::KINDS[$kind]['fields'];
        $match = array_filter(array_intersect_key($match, $fields), fn ($c) => $c !== null && isset($head[$c]));
        $groups = [];
        foreach ($fields as $key => [$name, $needed]) {
            if ($needed === 1 && ! isset($match[$key])) {
                throw new UserError("Choose the column for “{$name}”.");
            }
            is_string($needed) && $groups[$needed][] = $key;
        }
        foreach ($groups as $keys) {
            if (! array_intersect($keys, array_keys($match))) {
                throw new UserError('Choose a column for '.implode(' or ', array_map(fn ($k) => "“{$fields[$k][0]}”", $keys)).'.');
            }
        }
        $american = isset($match['date']) && $this->american(array_map(fn ($r) => $r[$match['date']] ?? '', $rows), $currency);
        $good = $bad = [];
        foreach ($rows as $i => $cells) {
            $row = array_map(fn ($c) => ($v = trim($cells[$c] ?? '')) !== '' && in_array(mb_strtolower($v), self::EMPTY, true) ? '' : $v, $match);
            $problem = $this->clean($row, $kind, $american, $tz);
            if ($problem) {
                $bad[] = ['row' => $first + $i, 'title' => mb_substr($row['title'] ?? $row['order'] ?? $row['word'] ?? $row['campaign'] ?? $row['code'] ?? '', 0, 80), 'problem' => $problem];
            } else {
                $good[] = $row;
            }
        }
        $days = array_filter(array_column($good, 'date'));

        return ['rows' => $good, 'problems' => $bad, 'match' => $match, 'head' => $head, 'from' => $days ? min($days)->setTimezone($tz)->toDateString() : null, 'to' => $days ? max($days)->setTimezone($tz)->toDateString() : null];
    }

    /** @param array{from: ?string, to: ?string} $period For figures without a day of their own */
    public function save(string $platform, string $name, string $currency, string $kind, string $file, array $checked, array $period, ?int $user): ReportUpload
    {
        if (! $checked['rows']) {
            throw new UserError('No row in this file can be imported.');
        }
        [$from, $to] = [$checked['from'] ?? $period['from'] ?? null, $checked['to'] ?? $period['to'] ?? null];
        if (in_array($kind, ['figures', 'words', 'ads'], true) && (! $from || ! $to)) {
            throw new UserError('Enter the first and the last day of this report.');
        }
        if ($kind === 'ads') {
            $this->mayKeepAds($platform, $currency, $from, $to);
        }
        $store = Store::where('platform', $platform)->where('name', $name)->where('status', 'connected')->first()
            ?? $this->limits->within('stores', fn () => Store::create(['platform' => $platform, 'mode' => 'file', 'name' => $name, 'currency' => $currency, 'status' => 'connected']));
        $upload = DB::transaction(function () use ($store, $currency, $kind, $file, $checked, $from, $to, $user) {
            $saved = match ($kind) {
                'orders' => $this->orders($store, $checked['rows']),
                'products' => $this->products($store, $checked['rows']),
                'returns' => $this->returns($store, $checked['rows']),
                'reviews' => $this->reviews($store, $checked['rows']),
                'ads' => $this->ads($store, $currency, $checked['rows'], $from, $to),
                default => $this->figures($store, $kind === 'words' ? 'word' : 'product', $checked['rows'], $from, $to),
            };
            $store->update(['last_synced_at' => now()]);
            $columns = [];
            foreach ($checked['match'] as $field => $column) {
                $columns[self::plain($checked['head'][$column])] = $field;
            }

            return ReportUpload::create(['store_id' => $store->id, 'user_id' => $user, 'kind' => $kind, 'file' => mb_substr($file, 0, 190), 'columns' => $columns, 'saved' => $saved, 'left_out' => count($checked['problems']), 'from' => $from, 'to' => $to]);
        });
        Audit::log('report.uploaded', $store->name, ['kind' => $kind, 'saved' => $upload->saved]);

        return $upload;
    }

    /** @return array{0: list<string>, 1: list<list<string>>, 2: int} Headings, rows, number of the first row in the file */
    private function table(UploadedFile $file, string $kind): array
    {
        $sheets = Sheet::is($file) ? Sheet::read($file, self::MOST) : [Csv::rows($file, self::MOST + 30)];
        $best = [-1, [], [], 0];
        foreach ($sheets as $rows) {
            // Some reports begin with a title or the name of the seller. The headings are the row that says the most.
            foreach (array_slice($rows, 0, 15, true) as $i => $row) {
                $known = count($this->guess($row, $kind));
                if ($known > $best[0] && count(array_filter($row)) > 1) {
                    $best = [$known, $row, array_slice($rows, $i + 1), $i + 2];
                }
            }
        }
        [, $head, $rows, $first] = $best;
        if (! $head || ! $rows) {
            throw new UserError('No table was found in this file. The first row must hold the names of the columns.');
        }
        if (count($rows) > self::MOST) {
            throw new UserError('This file has more than '.number_format(self::MOST).' rows. Split it, for example by month.');
        }

        return [$head, $rows, $first];
    }

    /** Last month's choice counts more than a guess. @return array<string, int> */
    private function match(array $head, string $platform, string $kind): array
    {
        $known = ReportUpload::where('kind', $kind)->whereIn('store_id', Store::where('platform', $platform)->select('id'))->latest('id')->first()?->columns ?? [];
        $match = [];
        foreach ($head as $i => $name) {
            $field = $known[self::plain($name)] ?? null;
            if ($field && ! isset($match[$field])) {
                $match[$field] = $i;
            }
        }

        return count($match) === count($known) && $known ? $match : $match + array_diff($this->guess($head, $kind), $match);
    }

    /** @return array<string, int> */
    private function guess(array $head, string $kind): array
    {
        $names = array_map(self::plain(...), $head);
        $match = [];
        foreach ([true, false] as $exact) {
            foreach (self::KINDS[$kind]['fields'] as $field => [, , $words]) {
                foreach ($words as $word) {
                    if (isset($match[$field])) {
                        break;
                    }
                    foreach ($names as $i => $name) {
                        // One short word inside a longer heading says too little.
                        if (! in_array($i, $match, true) && ($exact ? $name === $word : str_contains($word, ' ') && str_contains(" {$name} ", " {$word} "))) {
                            $match[$field] = $i;
                            break;
                        }
                    }
                }
            }
        }

        return $match;
    }

    private static function plain(string $name): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name)));
    }

    /** Turns texts into numbers and days. Returns what is wrong, or null. */
    private function clean(array &$row, string $kind, bool $american, string $tz): ?string
    {
        if (isset($row['order']) && $row['order'] === '') {
            return 'No order number';
        }
        if (in_array($kind, ['orders', 'products', 'returns', 'figures'], true) && ($row['code'] ?? '') === '' && ($row['title'] ?? '') === '') {
            return 'No product';
        }
        if (isset($row['word']) && $row['word'] === '') {
            return 'No search word';
        }
        if (isset($row['campaign']) && in_array(mb_strtolower($row['campaign']), ['', 'total', 'grand total'], true)) {
            return 'No campaign';
        }
        foreach (['spend', 'sales', 'total', 'discount', 'fee', 'delivery', 'price', 'amount', 'quantity', 'stock', 'shown', 'opened', 'bought', 'stars'] as $key) {
            if (! isset($row[$key])) {
                continue;
            }
            $number = Csv::number(preg_replace('/^\((.+)\)$/', '-$1', preg_replace('/₹|\$|€|£|%|\bRs\.?|\bINR\b|\bUSD\b/iu', '', $row[$key])));
            if ($number === '') {
                $row[$key] = null;
            } elseif (! is_numeric($number) || abs((float) $number) >= 1e12) {
                return '“'.self::KINDS[$kind]['fields'][$key][0].'” is not a number';
            } else {
                $row[$key] = $key === 'total' || $key === 'stock' ? (float) $number : abs((float) $number);
            }
        }
        if ($kind === 'orders' && $row['total'] === null) {
            return 'No amount';
        }
        if ($kind === 'reviews') {
            if (($row['stars'] ?? null) !== null && ($row['stars'] < 1 || $row['stars'] > 5)) {
                return 'The stars are not between 1 and 5';
            }
            if (($row['stars'] ?? null) === null && ($row['text'] ?? '') === '') {
                return 'No stars and no text';
            }
        }
        foreach (['send_by', 'sent_at', 'arrive_by', 'arrived_at'] as $key) {
            if (isset($row[$key])) {
                // Without a time the whole last day counts. An empty or strange one is no reason to refuse the order.
                $row[$key] = self::day($row[$key], $american, $tz)?->add(str_ends_with($key, '_by') && ! preg_match('/\d:\d\d/', $row[$key]) ? '86399 seconds' : '0 seconds');
            }
        }
        if (isset($row['date'])) {
            $day = self::day($row['date'], $american, $tz);
            if (! $day && in_array($kind, ['orders', 'returns', 'ads'], true)) {
                return $row['date'] === '' ? 'No day' : 'The day cannot be read';
            }
            if ($day?->isAfter(now()->addDays(2))) {
                return 'The day is in the future';
            }
            $row['date'] = $day;
        }

        return null;
    }

    /** Whether 03/04 means March 4. Any day above 12 decides, else the country of the currency does. */
    private function american(array $days, string $currency): bool
    {
        foreach ($days as $day) {
            if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-]\d{2,4}#', $day, $m) && ($m[1] > 12) !== ($m[2] > 12)) {
                return $m[2] > 12;
            }
        }

        return $currency === 'USD';
    }

    private static function day(string $text, bool $american, string $tz): ?CarbonImmutable
    {
        if (preg_match('/^\d{5}(\.\d+)?$/', $text)) {
            // Excel counts the days since 1899.
            return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, $tz)->addDays((int) $text)->addSeconds((int) round(fmod((float) $text, 1) * 86400))->utc();
        }
        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4}|\d{2})(.*)$#', $text, $m)) {
            [$d, $month] = $american ? [$m[2], $m[1]] : [$m[1], $m[2]];
            $year = strlen($m[3]) === 2 ? "20{$m[3]}" : $m[3];
            if (! checkdate((int) $month, (int) $d, (int) $year)) {
                return null;
            }
            $text = "{$year}-{$month}-{$d}{$m[4]}";
        } elseif (! preg_match('/\d{4}|\d{1,2}[ -][A-Za-z]{3}/', $text)) {
            return null;
        }
        try {
            $day = CarbonImmutable::parse($text, $tz)->utc();
        } catch (\Throwable) {
            return null;
        }

        return $day->year >= 2000 ? $day : null;
    }

    private static function code(array $row): string
    {
        return mb_substr(OwnList::code($row['title'] ?? '', $row['code'] ?? ''), 0, 100);
    }

    private function products(Store $store, array $rows): int
    {
        $items = [];
        foreach ($rows as $row) {
            $code = self::code($row);
            $web = fn (string $k) => preg_match('#^https?://#i', $row[$k] ?? '') ? $row[$k] : '';
            // Empty cells leave what is already known as it is.
            $items[$code] = array_filter(['external_id' => $code, 'sku' => $row['code'] ?? '', 'title' => $row['title'] ?? '', 'description' => $row['description'] ?? '', 'price' => $row['price'] ?? null, 'stock' => isset($row['stock']) ? (int) $row['stock'] : null, 'url' => $web('url'), 'images' => array_filter([$web('image')])],
                fn ($v) => $v !== '' && $v !== null && $v !== []);
        }

        return $this->keep($store, $items);
    }

    /** A product without a name keeps the one it has. New ones are called by their code until a list names them. */
    private function keep(Store $store, array $items, bool $onlyNew = false): int
    {
        foreach (array_chunk($items, 200, true) as $chunk) {
            $known = $store->products()->whereIn('external_id', array_map(strval(...), array_keys($chunk)))->pluck('title', 'external_id');
            $chunk = $onlyNew ? array_filter($chunk, fn ($i) => ! isset($known[$i['external_id']])) : $chunk;
            $this->catalog->saveProducts($store, array_values(array_map(fn ($i) => $i + ['title' => $known[$i['external_id']] ?? $i['external_id']], $chunk)), quiet: true);
        }

        return count($items);
    }

    private function orders(Store $store, array $rows): int
    {
        $orders = $products = $returns = [];
        foreach ($rows as $row) {
            $number = mb_substr($row['order'], 0, 190);
            $code = self::code($row);
            $title = ($row['title'] ?? '') ?: $code;
            $status = mb_strtolower($row['status'] ?? '');
            $back = ($row['reason'] ?? '') !== '' || preg_match('/return|refund|\brto\b/', $status);
            $gone = $back || preg_match('/cancel|void|failed|reject|undeliver/', $status);
            $pieces = max(0, (int) ($row['quantity'] ?? 1));
            $order = $orders[$number] ?? ['external_id' => $number, 'currency' => $store->currency, 'placed_at' => $row['date'], 'total' => 0.0, 'status' => null, 'discount' => null, 'fee' => null, 'delivery' => null, 'lines' => []];
            foreach (['send_by' => false, 'sent_at' => false, 'arrive_by' => true, 'arrived_at' => true] as $key => $last) {
                if ($at = $row[$key] ?? null) {
                    $old = $order[$key] ?? $at;
                    $order[$key] = $last ? $at->max($old) : $at->min($old);
                }
            }
            foreach (['fee', 'delivery'] as $cost) {
                if (isset($row[$cost])) {
                    $order[$cost] = ($order[$cost] ?? 0) + $row[$cost];
                }
            }
            if (! $gone) {
                $order['total'] += $row['total'];
                if (isset($row['discount'])) {
                    $order['discount'] = ($order['discount'] ?? 0) + $row['discount'];
                }
                $order['status'] = mb_substr($status ?: 'completed', 0, 30);
                $order['lines'][] = ['product_ref' => $code, 'title' => $title, 'quantity' => $pieces, 'total' => $row['total']];
            }
            $order['gone'] = $back ? 'refunded' : 'cancelled';
            $orders[$number] = $order;
            if ($back) {
                // The order above already leaves this money out.
                $returns["{$number}:{$code}"] = ['product_ref' => $code, 'title' => mb_substr($title, 0, 250), 'quantity' => max(1, $pieces), 'reason' => mb_substr($row['reason'] ?? '', 0, 250) ?: null, 'amount' => null, 'returned_on' => $row['date']->toDateString()];
            }
            $products[$code] ??= ['external_id' => $code, 'sku' => $row['code'] ?? '', 'title' => $title] + ($pieces && $row['total'] > 0 ? ['price' => round($row['total'] / $pieces, 2)] : []);
        }
        foreach (array_chunk($orders, 200) as $chunk) {
            $this->catalog->saveOrders($store, array_map(function ($o) {
                // Nothing of it was kept, so the whole order is gone.
                $o['status'] ??= $o['gone'];
                unset($o['gone']);

                return array_filter($o, fn ($v) => $v !== null);
            }, $chunk), quiet: true);
        }
        $this->keep($store, $products, onlyNew: true);
        $this->keepReturns($store, $returns);

        return count($orders);
    }

    private function returns(Store $store, array $rows): int
    {
        $returns = [];
        foreach ($rows as $row) {
            $code = self::code($row);
            $key = mb_substr($row['order'], 0, 85).":{$code}";
            $returns[$key] = ['product_ref' => $code, 'title' => mb_substr(($row['title'] ?? '') ?: $code, 0, 250), 'quantity' => max(1, (int) ($row['quantity'] ?? 1)), 'reason' => mb_substr($row['reason'] ?? '', 0, 250) ?: null, 'amount' => $row['amount'] ?? null, 'returned_on' => $row['date']->toDateString(), 'order' => $row['order']];
        }
        foreach (array_chunk($returns, 200, true) as $chunk) {
            $lines = OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.store_id', $store->id)->whereNotIn('orders.status', Order::LOST)->whereIn('orders.external_id', array_column($chunk, 'order'))
                ->get(['orders.external_id', 'product_ref', 'order_items.total', 'order_items.quantity'])->keyBy(fn ($l) => "{$l->external_id}:{$l->product_ref}");
            foreach ($chunk as $key => $r) {
                $line = $lines["{$r['order']}:{$r['product_ref']}"] ?? null;
                // Without a line in a counted order, the money was never counted as sales.
                $chunk[$key]['amount'] = $line ? min((float) $line->total, $r['amount'] ?? (float) $line->total * min(1, $r['quantity'] / max(1, $line->quantity))) : null;
                unset($chunk[$key]['order']);
            }
            $this->keepReturns($store, $chunk);
        }

        return count($returns);
    }

    private function keepReturns(Store $store, array $returns): void
    {
        $rows = [];
        foreach ($returns as $key => $r) {
            $rows[] = ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'external_id' => mb_substr((string) $key, 0, 190)] + $r;
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            ProductReturn::upsert($chunk, ['store_id', 'external_id'], ['title', 'quantity', 'reason', 'amount', 'returned_on']);
        }
    }

    private function reviews(Store $store, array $rows): int
    {
        $list = [];
        foreach ($rows as $row) {
            $code = ($row['code'] ?? '') !== '' || ($row['title'] ?? '') !== '' ? self::code($row) : null;
            $text = mb_substr($row['text'] ?? '', 0, 4000) ?: null;
            $key = mb_substr($row['review'] ?? '', 0, 190) ?: md5("{$code}|{$text}|".($row['stars'] ?? '').'|'.($row['date'] ?? ''));
            $list[$key] = ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'external_id' => $key, 'product_ref' => $code, 'title' => mb_substr($row['title'] ?? '', 0, 250) ?: null, 'stars' => isset($row['stars']) ? (int) round($row['stars']) : null, 'text' => $text, 'written_on' => ($row['date'] ?? null)?->toDateString(), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk(array_values($list), 200) as $chunk) {
            Review::upsert($chunk, ['store_id', 'external_id'], ['stars', 'text', 'updated_at']);
        }

        return count($list);
    }

    private function mayKeepAds(string $platform, string $currency, string $from, string $to): void
    {
        if (CarbonImmutable::parse($from)->diffInDays($to) >= self::ADS_DAYS) {
            throw new UserError('Choose a report of at most '.self::ADS_DAYS.' days. Then it can stand next to your other ads.');
        }
        if ($platform === 'amazon' && CampaignMetric::where('source', 'amazon_ads')->whereNotNull('channel_account_id')->get(['figures'])->contains(fn ($m) => ($m->figures['currency'] ?? null) === $currency)) {
            throw new UserError('Your Amazon ads already arrive by themselves. With this file they would count twice.');
        }
        if (CarbonImmutable::parse($to)->lt(now()->subDays(35))) {
            throw new UserError('This report is older than five weeks. Upload a newer one.');
        }
    }

    /** One row per campaign. The newest report counts, because the ads page shows one month. */
    private function ads(Store $store, string $currency, array $rows, string $from, string $to): int
    {
        $list = [];
        foreach ($rows as $row) {
            $name = mb_substr($row['campaign'], 0, 250);
            $one = $list[$name] ?? ['spend' => 0.0, 'sales' => 0.0, 'results' => 0.0, 'clicks' => 0, 'impressions' => 0];
            foreach (['spend' => 'spend', 'sales' => 'sales', 'results' => 'bought', 'clicks' => 'opened', 'impressions' => 'shown'] as $key => $field) {
                $one[$key] += $row[$field] ?? 0;
            }
            $list[$name] = $one;
        }
        CampaignMetric::where('store_id', $store->id)->delete();
        foreach (array_chunk($list, 200, true) as $chunk) {
            CampaignMetric::insert(array_map(fn ($name, $f) => ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'source' => mb_substr("{$store->platform}_ads", 0, 30), 'campaign_name' => (string) $name, 'figures' => json_encode(array_map(fn ($v) => round($v, 2), $f) + ['currency' => $currency, 'from' => $from, 'to' => $to]), 'created_at' => now(), 'updated_at' => now()], array_keys($chunk), $chunk));
        }

        return count($list);
    }

    /** A newer report of the same days replaces the older one, so nothing counts twice. */
    private function figures(Store $store, string $kind, array $rows, string $from, string $to): int
    {
        $list = [];
        foreach ($rows as $row) {
            $name = $kind === 'word' ? mb_substr(mb_strtolower($row['word']), 0, 190) : self::code($row);
            $one = $list[$name] ?? ['tenant_id' => $store->tenant_id, 'store_id' => $store->id, 'kind' => $kind, 'name' => $name, 'title' => mb_substr($row['title'] ?? '', 0, 250) ?: null, 'from' => $from, 'to' => $to, 'shown' => null, 'opened' => null, 'bought' => null];
            foreach (['shown', 'opened', 'bought'] as $key) {
                if (isset($row[$key])) {
                    $one[$key] = (int) $one[$key] + (int) $row[$key];
                }
            }
            $list[$name] = $one;
        }
        ListingFigure::where('store_id', $store->id)->where('kind', $kind)->where('from', '<=', $to)->where('to', '>=', $from)->delete();
        foreach (array_chunk(array_values($list), 300) as $chunk) {
            ListingFigure::insert($chunk);
        }

        return count($list);
    }
}
