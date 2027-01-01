<?php

namespace App\Catalog;

use App\Campaigns\SplitTests;
use App\Contacts\Buyer;
use App\Contacts\Contacts;
use App\Models\Approval;
use App\Models\Basket;
use App\Models\ContentItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Support\SafeHttp;
use App\Workflows\WorkflowEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Saves shop data a page at a time and starts automations for real changes. */
class Catalog
{
    private const TRACKED = ['title', 'description', 'price', 'status', 'stock', 'meta_title', 'meta_description'];

    public function __construct(private WorkflowEngine $workflows) {}

    /**
     * Existing rows are read with one query for the whole page and unchanged rows are not written.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  bool  $quiet  First import: nothing "happened", so no automation starts
     */
    public function saveProducts(Store $store, array $items, bool $quiet = false): void
    {
        $threshold = config('growvia.low_stock_threshold');
        $events = [];
        DB::transaction(function () use ($store, $items, $quiet, $threshold, &$events) {
            $this->lock($store);
            $known = $store->products()->whereIn('external_id', array_column($items, 'external_id'))->get()->keyBy('external_id');
            foreach ($items as $data) {
                $data['title'] = mb_substr($data['title'], 0, 250);
                foreach (['sku', 'meta_title'] as $short) {
                    $data[$short] = isset($data[$short]) ? mb_substr($data[$short], 0, 250) : null;
                }
                if (isset($data['url'])) {
                    $data['url'] = SafeHttp::link($data['url']);
                }
                if (isset($data['images'])) {
                    $data['images'] = array_values(array_filter(array_map(SafeHttp::link(...), $data['images'])));
                }
                $p = $known[$data['external_id']] ?? new Product(['store_id' => $store->id]);
                $isNew = ! $p->exists;
                $oldStock = $p->stock;
                $p->fill($data);
                $p->currency ??= $store->currency;
                $p->score = self::score($p)['score'];
                $changed = $isNew || $p->isDirty(self::TRACKED);
                $p->save();
                $known[$data['external_id']] = $p;
                if ($quiet || ! $changed) {
                    continue;
                }
                $version = $p->id.':'.md5(json_encode($p->only(self::TRACKED)).$p->updated_at?->getTimestamp());
                $context = WorkflowEngine::about($p);
                $events[] = $isNew ? ['product.created', $context, "product:{$p->id}"] : ['product.updated', $context, "product:{$version}"];
                if ($p->stock !== null && ($isNew || $oldStock === null || $oldStock > $p->stock)) {
                    // Each automation may have its own idea of "low".
                    $events[] = ['product.low_stock', $context, "stock:{$version}", function ($w) use ($p, $isNew, $oldStock, $threshold) {
                        $low = $w->trigger_config['below'] ?? $threshold + 1;

                        return $p->stock < $low && ($isNew || $oldStock === null || $oldStock >= $low);
                    }];
                }
            }
        });
        $this->workflows->fireAll($events);
    }

    /** @param list<array<string, mixed>> $items */
    public function saveOrders(Store $store, array $items, bool $quiet = false): void
    {
        $events = [];
        DB::transaction(function () use ($store, $items, $quiet, &$events) {
            $this->lock($store);
            $known = Order::where('store_id', $store->id)->whereIn('external_id', array_column($items, 'external_id'))->get()->keyBy('external_id');
            $withLines = OrderItem::whereIn('order_id', $known->pluck('id'))->distinct()->pluck('order_id')->flip();
            foreach ($items as $data) {
                $lines = $data['lines'] ?? [];
                $person = array_intersect_key($data, ['email' => 1, 'name' => 1, 'agreed' => 1]);
                unset($data['lines'], $data['email'], $data['name'], $data['agreed']);
                // A page test left the random number of the browser. Only its fingerprint is kept.
                $data['visit'] = is_string($data['visit'] ?? null) && preg_match('/^[0-9a-f]{32}$/D', $data['visit']) ? SplitTests::hash($data['visit']) : null;
                if (! $data['visit']) {
                    unset($data['visit']);
                }
                if (isset($person['email'])) {
                    // The address itself is never written on the order.
                    $data['buyer'] = Buyer::key($store->tenant_id, $person['email']);
                    isset($person['agreed']) && Contacts::heard($person['email'], $person['name'] ?? null, $person['agreed']);
                }
                if (array_key_exists('country', $data)) {
                    $data['country'] = preg_match('/^[A-Z]{2}$/', strtoupper((string) $data['country'])) ? strtoupper($data['country']) : null;
                }
                $o = $known[$data['external_id']] ?? new Order(['store_id' => $store->id]);
                $isNew = ! $o->exists;
                $o->fill($data)->save();
                $known[$data['external_id']] = $o;
                if ($lines && ($isNew || $o->wasChanged() || ! isset($withLines[$o->id]))) {
                    $this->saveLines($o, $lines);
                }
                if ($isNew && ! $quiet) {
                    $events[] = ['order.created', ['order_id' => $o->id, 'total' => $o->total, 'currency' => $o->currency, 'status' => $o->status, 'country' => $o->country], "order:{$o->id}"];
                }
            }
        });
        $this->workflows->fireAll($events);
    }

    /** @param list<array{external_id: string, left_at: string, done: bool, email: ?string, name: ?string, agreed: ?bool}> $baskets */
    public function saveBaskets(Store $store, array $baskets): void
    {
        foreach ($baskets as $b) {
            $buyer = Buyer::key($store->tenant_id, $b['email']);
            if ($b['done'] || ! $buyer) {
                Basket::where('store_id', $store->id)->where('external_id', $b['external_id'])->delete();

                continue;
            }
            isset($b['agreed']) && Contacts::heard($b['email'], $b['name'], $b['agreed']);
            Basket::updateOrCreate(['store_id' => $store->id, 'external_id' => $b['external_id']], ['buyer' => $buyer, 'left_at' => CarbonImmutable::parse($b['left_at'])->utc()]);
        }
    }

    /** @param list<array{product_ref: ?string, title: string, quantity: int, total: mixed}> $lines */
    private function saveLines(Order $order, array $lines): void
    {
        OrderItem::where('order_id', $order->id)->delete();
        OrderItem::insert(array_map(fn ($l) => ['tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'title' => mb_substr($l['title'], 0, 250), 'quantity' => max(0, (int) $l['quantity']), 'total' => $l['total'] ?? 0] + $l, $lines));
    }

    /**
     * Products read from the public website are replaced by the real ones once the shop is connected.
     * Drafts and approvals move along; anything without a match stays with the website copy.
     */
    public function adopt(Store $store): void
    {
        $web = Store::where('platform', 'web')->first();
        if (! $web || $web->is($store)) {
            return;
        }
        $clean = fn (?string $v) => mb_strtolower(trim((string) $v));
        $path = fn (?string $url) => rtrim((string) parse_url((string) $url, PHP_URL_PATH), '/');
        $real = $store->products()->get(['id', 'title', 'url', 'sku']);
        $byUrl = $real->filter(fn ($p) => $path($p->url) !== '')->keyBy(fn ($p) => $path($p->url));
        $bySku = $real->filter(fn ($p) => $p->sku)->keyBy(fn ($p) => $clean($p->sku));
        $byTitle = $real->keyBy(fn ($p) => $clean($p->title));
        DB::transaction(function () use ($web, $clean, $path, $byUrl, $bySku, $byTitle) {
            foreach ($web->products()->get(['id', 'title', 'url', 'sku']) as $old) {
                $match = $byUrl[$path($old->url)] ?? ($old->sku ? $bySku[$clean($old->sku)] ?? null : null) ?? $byTitle[$clean($old->title)] ?? null;
                if (! $match) {
                    continue;
                }
                ContentItem::where('product_id', $old->id)->update(['product_id' => $match->id]);
                foreach (Approval::where('action_type', 'publish_product')->whereIn('status', ['pending', 'waiting'])->where('payload->product_id', $old->id)->get() as $approval) {
                    // The website shows less than the shop knows. From now on the text of the shop counts.
                    $approval->update(['payload' => ['product_id' => $match->id, 'before' => Product::find($match->id)->only(['title', 'description', 'meta_title', 'meta_description'])] + $approval->payload]);
                }
                // What people entered moves along, unless the product in the shop already has it.
                $match->refresh()->fill(array_filter($old->refresh()->only(['facts', 'not_true', 'unit_cost']), fn ($v, $k) => $v !== null && $match->{$k} === null, ARRAY_FILTER_USE_BOTH))->save();
                $old->delete();
            }
            if (! $web->products()->exists()) {
                $web->delete();
            }
        });
    }

    /** @return array{score: int, checks: list<array{label: string, passed: bool, points: int}>} */
    public static function score(Product $p): array
    {
        $images = count($p->images ?? []);
        $checks = [
            ['Title has 20 to 70 characters', mb_strlen($p->title) >= 20 && mb_strlen($p->title) <= 70, 20],
            ['Description has 150 characters or more', mb_strlen((string) $p->description) >= 150, 25],
            ['Has a photo', $images >= 1, 15],
            ['Has three or more photos', $images >= 3, 5],
            ['Has a price', $p->price !== null, 10],
            ['Has a product code (SKU)', (bool) $p->sku, 5],
            ['Has details like size or material', (bool) $p->specs, 5],
            ['Has a title for Google', (bool) $p->meta_title, 7],
            ['Has a description for Google', (bool) $p->meta_description, 8],
        ];

        return [
            'score' => array_sum(array_map(fn ($c) => $c[1] ? $c[2] : 0, $checks)),
            'checks' => array_map(fn ($c) => ['label' => $c[0], 'passed' => $c[1], 'points' => $c[2]], $checks),
        ];
    }

    /** A message from the shop and a planned update can bring the same record together. The second one waits and then sees it. */
    private function lock(Store $store): void
    {
        Store::whereKey($store->id)->lockForUpdate()->first(['id']);
    }
}
