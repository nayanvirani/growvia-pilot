<?php

namespace App\Growth;

use App\Catalog\Stock;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\Store;
use Carbon\CarbonImmutable;

/** What runs out, what stands still and what comes back, and why. */
class Returns
{
    private const DAYS = 30;

    /** Fewer sold pieces than this say nothing about a product. */
    private const FEWEST = 5;

    private const ADVICE = ['size' => 'Add the size to the titles', 'colour' => 'Show the colour in daylight', 'picture' => 'Compare your pictures with the real product', 'quality' => 'Say the material clearly and check your supplier', 'damage' => 'Improve the packing', 'delivery' => 'Name a delivery time you can keep', 'missing' => 'Write in the title how many pieces are inside'];

    public function overview(): array
    {
        $soon = Stock::runningOut();
        $products = $this->products();

        return [
            'soon' => array_slice($soon, 0, 10), 'soon_count' => count($soon), 'still_count' => Stock::standingStill()->count(), 'still_days' => Stock::STILL, 'enough' => Stock::ENOUGH,
            'returns' => $this->rate(), 'reasons' => $this->reasons(), 'products' => array_slice($products, 0, 10), 'days' => self::DAYS,
        ];
    }

    /** Returns out of 100 sold pieces, only for shops that tell about returns. Null without any report. */
    private function rate(): ?array
    {
        $stores = ProductReturn::distinct()->pluck('store_id');
        if ($stores->isEmpty()) {
            return null;
        }
        $share = function (int $from, int $to) use ($stores): ?array {
            [$a, $b] = [CarbonImmutable::now()->subDays($from), CarbonImmutable::now()->subDays($to)];
            $sold = (int) OrderItem::query()->join('orders', fn ($j) => $j->on('orders.id', '=', 'order_items.order_id')->on('orders.tenant_id', '=', 'order_items.tenant_id'))->whereIn('orders.store_id', $stores)->whereNotIn('orders.status', ['cancelled', 'canceled', 'failed'])->where('placed_at', '>=', $a)->where('placed_at', '<', $b)->sum('quantity');
            $back = (int) ProductReturn::where('returned_on', '>=', $a->toDateString())->where('returned_on', '<', $b->toDateString())->sum('quantity');

            return ['back' => $back, 'sold' => $sold, 'rate' => $sold >= self::FEWEST ? round(100 * $back / $sold, 1) : null];
        };

        // The day after today is included, so that returns of today count.
        return ['now' => $share(self::DAYS, -1), 'before' => $share(2 * self::DAYS, self::DAYS), 'last' => ProductReturn::max('returned_on')];
    }

    private function reasons(): array
    {
        $groups = [];
        $names = Store::pluck('name', 'id');
        foreach (ProductReturn::where('returned_on', '>=', now()->subDays(90)->toDateString())->whereNotNull('reason')->groupBy('reason', 'store_id')->selectRaw('reason, store_id, SUM(quantity) as n')->toBase()->get() as $r) {
            $topic = Reviews::topics(str_replace('_', ' ', $r->reason))[0] ?? null;
            $key = $topic ?? mb_strtolower($r->reason);
            $groups[$key] ??= ['name' => $topic ? Reviews::TOPICS[$topic][0] : mb_strimwidth(mb_strtoupper(mb_substr($w = str_replace('_', ' ', mb_strtolower($r->reason)), 0, 1)).mb_substr($w, 1), 0, 80, '…'), 'count' => 0, 'stores' => [], 'do' => self::ADVICE[$topic ?? ''] ?? null];
            $groups[$key]['count'] += (int) $r->n;
            $groups[$key]['stores'][$r->store_id] = ($groups[$key]['stores'][$r->store_id] ?? 0) + (int) $r->n;
        }
        usort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_map(function ($g) use ($names) {
            arsort($g['stores']);

            return ['mostly' => count($names) > 1 ? $names[array_key_first($g['stores'])] ?? null : null] + array_diff_key($g, ['stores' => 1]);
        }, array_slice($groups, 0, 8));
    }

    /** @return list<array> Products that come back most, out of what was sold in 90 days */
    public function products(): array
    {
        $since = CarbonImmutable::now()->subDays(90);
        $sold = OrderItem::query()->join('orders', fn ($j) => $j->on('orders.id', '=', 'order_items.order_id')->on('orders.tenant_id', '=', 'order_items.tenant_id'))->where('placed_at', '>=', $since)->whereNotIn('orders.status', ['cancelled', 'canceled', 'failed'])
            ->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, SUM(quantity) as n')->toBase()->get()->mapWithKeys(fn ($r) => ["{$r->store_id}:{$r->product_ref}" => (int) $r->n]);
        $back = ProductReturn::where('returned_on', '>=', $since->toDateString())->whereNotNull('product_ref')->groupBy('store_id', 'product_ref')->selectRaw('store_id, product_ref, MAX(title) as title, SUM(quantity) as n')->toBase()->orderByRaw('SUM(quantity) DESC')->limit(500)->get();
        $ids = Product::whereIn('store_id', $back->pluck('store_id')->unique())->whereIn('external_id', $back->pluck('product_ref'))->get(['id', 'store_id', 'external_id', 'title'])->keyBy(fn ($p) => "{$p->store_id}:{$p->external_id}");
        $names = Store::pluck('name', 'id');
        $rows = $back->map(function ($r) use ($sold, $ids, $names) {
            $key = "{$r->store_id}:{$r->product_ref}";
            $n = $sold[$key] ?? 0;

            return ['id' => $ids[$key]->id ?? null, 'title' => $ids[$key]->title ?? $r->title, 'store' => $names[$r->store_id] ?? '', 'back' => (int) $r->n, 'sold' => $n, 'rate' => $n >= self::FEWEST ? round(100 * $r->n / $n, 1) : null];
        })->all();
        usort($rows, fn ($a, $b) => [$b['rate'] ?? -1, $b['back']] <=> [$a['rate'] ?? -1, $a['back']]);

        return $rows;
    }
}
