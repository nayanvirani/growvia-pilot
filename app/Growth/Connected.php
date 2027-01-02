<?php

namespace App\Growth;

use App\Catalog\Matches;
use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\ContentItem;
use App\Models\Document;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Reports\Forecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Everything about one product on one page, and what a late delivery would touch. Only known facts: what is missing is null. */
class Connected
{
    /** How late a delivery is in the example. */
    public const LATE = 14;

    /** Fewer buyers say nothing, and could point to a person. */
    private const FEWEST = 5;

    public static function show(Tenant $tenant, Product $product): array
    {
        $same = Matches::of($product)->with('store:id,name,status,mode')->get();
        $ids = $same->pluck('id')->all();
        $suppliers = self::suppliers($ids);

        return [
            'id' => $product->id, 'title' => $product->title, 'currency' => $product->currency, 'cost' => $same->whereNotNull('unit_cost')->value('unit_cost'),
            'suppliers' => $suppliers, 'places' => self::places($same), 'ads' => self::ads($ids),
            'posts' => ContentItem::whereIn('product_id', $ids)->where('status', 'scheduled')->where('scheduled_at', '>=', now())->count(),
            'buyers' => self::buyers($same), 'late' => $suppliers ? self::late($tenant, $suppliers[0]['name']) : null,
        ];
    }

    /** Who sold it to the shop, the newest first. @return list<array> */
    private static function suppliers(array $ids): array
    {
        $found = [];
        foreach (Document::where('kind', 'invoice')->where('status', '!=', 'dropped')->whereNotNull('supplier')->latest('dated_on')->latest('id')->limit(200)->get() as $d) {
            foreach ($d->lines as $l) {
                if (in_array($l['product_id'] ?? null, $ids, true)) {
                    $found[mb_strtolower($d->supplier)] ??= ['name' => $d->supplier, 'price' => (float) $l['price'], 'currency' => $d->currency, 'on' => $d->dated_on?->toDateString(), 'days' => null];
                }
            }
        }
        foreach ($found as &$f) {
            $came = self::orders($f['name'])->whereNotNull('came_on');
            $f['days'] = $came->isEmpty() ? null : (int) round($came->avg(fn ($p) => $p->ordered_on->diffInDays($p->came_on)));
        }

        return array_values($found);
    }

    private static function orders(string $supplier): Collection
    {
        return Purchase::whereRaw('LOWER(supplier) = ?', [mb_strtolower($supplier)])->latest('ordered_on')->limit(50)->get();
    }

    /** @return list<array{store: string, pieces: int, stock: ?int}> */
    private static function places(Collection $same): array
    {
        $sold = self::sold($same)->where('placed_at', '>=', now()->subDays(30))->groupBy('orders.store_id')->selectRaw('orders.store_id, SUM(order_items.quantity) as n')->toBase()->pluck('n', 'store_id');

        return $same->filter(fn ($p) => $p->store && $p->status === 'active')->map(fn ($p) => ['store' => $p->store->name, 'pieces' => (int) ($sold[$p->store_id] ?? 0), 'stock' => $p->stock])->sortByDesc('pieces')->values()->all();
    }

    private static function sold(Collection $same)
    {
        return OrderItem::sold()->where(function ($q) use ($same) {
            foreach ($same as $p) {
                $q->orWhere(fn ($x) => $x->where('orders.store_id', $p->store_id)->where('order_items.product_ref', $p->external_id));
            }
        });
    }

    /** Ads that were started here for this product and still run. @return list<array{from: string, name: string}> */
    private static function ads(array $ids): array
    {
        return Approval::where('action_type', 'start_ad')->where('status', 'executed')->whereIn('payload->product_id', $ids)->latest('id')->limit(20)->get()
            ->filter(fn ($a) => ($a->payload['until'] ?? '') >= now()->toDateString() && ! ($a->payload['stopped'] ?? false))
            ->map(fn ($a) => ['from' => CampaignMetric::from($a->payload['source']), 'name' => $a->payload['name']])->values()->all();
    }

    private static function buyers(Collection $same): ?array
    {
        $people = self::sold($same)->whereNotNull('orders.buyer')->where('placed_at', '>=', now()->subYear())->distinct()->limit(20000)->toBase()->pluck('orders.buyer');
        if ($people->count() < self::FEWEST) {
            return null;
        }
        $again = 0;
        foreach ($people->chunk(1000) as $some) {
            $again += Order::whereNotIn('status', Order::LOST)->whereIn('buyer', $some->values())->groupBy('buyer')->havingRaw('COUNT(*) > 1')->toBase()->pluck('buyer')->count();
        }

        return ['people' => $people->count(), 'again' => (int) round(100 * $again / $people->count())];
    }

    /** What is touched when the next delivery of this supplier comes two weeks late. */
    private static function late(Tenant $tenant, string $supplier): array
    {
        $ids = [];
        foreach (Document::where('kind', 'invoice')->where('status', '!=', 'dropped')->whereRaw('LOWER(supplier) = ?', [mb_strtolower($supplier)])->latest('id')->limit(200)->get() as $d) {
            $ids = [...$ids, ...array_filter(array_column($d->lines, 'product_id'))];
        }
        $keys = Product::whereIn('id', array_unique($ids))->get(['id', 'same_as'])->map(Matches::key(...))->unique();
        $mine = Product::whereIn('id', $keys)->orWhereIn('same_as', $keys)->pluck('id')->all();
        $forecast = Forecast::products($tenant, 300);
        $today = CarbonImmutable::today($tenant->timezone);
        // An order that is on its way says when it should come. Without one, the usual days count from today.
        $open = self::orders($supplier)->whereNull('came_on')->first(fn ($p) => $p->promised_on !== null);
        $due = $open ? max(0, (int) $today->diffInDays($open->promised_on)) : $forecast['lead'];
        $items = [];
        $sum = [];
        foreach ($forecast['items'] as $i) {
            if (! in_array($i['id'], $mine, true) || $i['stock'] === null || $i['likely'] < 1) {
                continue;
            }
            $lasts = $i['stock'] * Forecast::DAYS / $i['likely'];
            $empty = min(self::LATE, max(0, $due + self::LATE - $lasts));
            if ($empty < 1) {
                continue;
            }
            $lost = $i['price'] === null ? null : round($empty * $i['likely'] / Forecast::DAYS * $i['price']);
            $items[] = ['id' => $i['id'], 'title' => $i['title'], 'days' => (int) round($empty), 'lost' => $lost, 'currency' => $i['currency']];
            if ($lost !== null) {
                $sum[$i['currency']] = ($sum[$i['currency']] ?? 0) + $lost;
            }
        }

        return ['supplier' => $supplier, 'days' => self::LATE, 'due' => $due, 'ordered' => $open !== null, 'products' => count($mine), 'items' => $items, 'lost' => $sum, 'ads' => $items ? count(self::ads(array_column($items, 'id'))) : 0];
    }
}
