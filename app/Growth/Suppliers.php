<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\Document;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Reports\Risks;
use App\Support\Words;
use Carbon\CarbonImmutable;

/** Offers side by side and how reliable each supplier was. Only from own papers and notes. No AI, and nothing is ordered. */
class Suppliers
{
    /** Names are the same product when this share of the words fits. */
    private const ALIKE = 0.6;

    public static function show(Tenant $tenant): array
    {
        $home = Prices::rules($tenant)['currency'];

        return ['currency' => $home, 'groups' => self::offers(), 'suppliers' => self::known($tenant, $home), 'open' => Purchase::latest('ordered_on')->latest('id')->limit(50)->get(['id', 'supplier', 'what', 'ordered_on', 'promised_on', 'came_on']), 'today' => now($tenant->timezone)->toDateString()];
    }

    /** One group for each thing that was offered, the cheapest start first. @return list<array> */
    private static function offers(): array
    {
        $lines = [];
        $titles = [];
        foreach (Document::where('kind', 'offer')->where('status', '!=', 'dropped')->latest('id')->limit(100)->get() as $d) {
            foreach ($d->lines as $l) {
                $lines[] = ['document' => $d->id, 'supplier' => $d->supplier ?? $d->name, 'name' => $l['name'], 'product' => $l['product_id'] ?? null, 'price' => (float) $l['price'], 'currency' => $d->currency, 'on' => ($d->dated_on ?? $d->created_at)->toDateString(),
                    'pieces' => $d->terms['pieces'] ?? null, 'days' => $d->terms['days'] ?? null, 'proof' => $d->terms['proof'] ?? null, 'words' => Words::of($l['name'])];
            }
        }
        $products = Product::whereIn('id', array_filter(array_column($lines, 'product')))->pluck('title', 'id');
        $groups = [];
        foreach ($lines as $l) {
            $key = null;
            foreach ($groups as $k => $g) {
                $same = $l['product'] && $g['product'] ? $l['product'] === $g['product'] : $l['words'] && Words::share($l['words'], $g['words']) >= self::ALIKE && Words::share($g['words'], $l['words']) >= self::ALIKE;
                if ($same) {
                    $key = $k;
                    break;
                }
            }
            if ($key === null) {
                $groups[] = ['product' => $l['product'], 'words' => $l['words'], 'name' => $products[$l['product']] ?? $l['name'], 'offers' => []];
                $key = array_key_last($groups);
            }
            $groups[$key]['offers'][] = array_diff_key($l, ['words' => 1, 'product' => 1]) + ['start' => $l['pieces'] ? round($l['pieces'] * $l['price'], 2) : null];
        }
        usort($groups, fn ($a, $b) => count($b['offers']) <=> count($a['offers']));

        return array_map(function ($g) {
            usort($g['offers'], fn ($a, $b) => $a['price'] <=> $b['price']);

            return ['name' => $g['name'], 'product' => $g['product'], 'offers' => array_slice($g['offers'], 0, 8), 'say' => self::say($g['offers'])];
        }, array_slice($groups, 0, 30));
    }

    /** One careful sentence. It never says “order”. */
    private static function say(array $offers): ?string
    {
        if (count($offers) < 2 || count(array_unique(array_column($offers, 'currency'))) > 1) {
            return count($offers) < 2 ? null : 'These offers are in different currencies, so the prices cannot be compared directly.';
        }
        $cheap = $offers[0];
        $small = array_filter($offers, fn ($o) => $o['start'] !== null);
        usort($small, fn ($a, $b) => $a['start'] <=> $b['start']);
        $small = $small[0] ?? null;
        $text = $small && $small['supplier'] !== $cheap['supplier'] ? "{$cheap['supplier']} has the lowest price, {$small['supplier']} needs the least money to start." : "{$cheap['supplier']} has the lowest price".($small ? ' and needs the least money to start.' : '.');
        $ask = ($small ?? $cheap)['proof'] === null || ($small ?? $cheap)['proof'] === 'missing' ? ' Nobody has seen the quality yet, so ask '.($small ?? $cheap)['supplier'].' for a sample first.' : '';

        return $text.$ask;
    }

    /** Share of what was bought in a year, and how often deliveries were on time. @return list<array> */
    private static function known(Tenant $tenant, string $home): array
    {
        $from = now()->subYear();
        $paid = Document::where('kind', 'invoice')->where('status', '!=', 'dropped')->where('currency', $home)->whereNotNull('supplier')->where('created_at', '>=', $from)->groupBy('supplier')->selectRaw('supplier, SUM(total) as total, COUNT(*) as n')->toBase()->get()->keyBy(fn ($r) => mb_strtolower($r->supplier));
        $sum = (float) $paid->sum('total');
        $came = Purchase::where('ordered_on', '>=', $from->toDateString())->get()->groupBy(fn ($p) => mb_strtolower($p->supplier));
        $today = CarbonImmutable::today($tenant->timezone)->toDateString();
        $list = [];
        foreach ($paid->keys()->merge($came->keys())->unique() as $key) {
            $mine = $came[$key] ?? collect();
            $there = $mine->whereNotNull('came_on');
            $judged = $mine->filter(fn ($p) => $p->promised_on && ($p->came_on || $p->promised_on->toDateString() < $today));
            $list[] = ['name' => $paid[$key]->supplier ?? $mine->first()->supplier, 'share' => $sum > 0 && isset($paid[$key]) ? (int) round(100 * $paid[$key]->total / $sum) : null, 'invoices' => (int) ($paid[$key]->n ?? 0),
                'on_time' => $judged->filter(fn ($p) => $p->came_on && $p->came_on->lte($p->promised_on))->count(), 'judged' => $judged->count(), 'days' => $there->isEmpty() ? null : (int) round($there->avg(fn ($p) => $p->ordered_on->diffInDays($p->came_on)))];
        }
        usort($list, fn ($a, $b) => [$b['share'] ?? -1, $b['judged']] <=> [$a['share'] ?? -1, $a['judged']]);
        $limit = $tenant->outlook['share'] ?? Risks::SHARE;

        return array_map(fn ($s) => $s + ['much' => $s['share'] !== null && $s['share'] > $limit && count($list) > 1], array_slice($list, 0, 30));
    }

    /** The days deliveries really took, for the forecast. Null with fewer than 3. */
    public static function days(): ?int
    {
        $list = Purchase::whereNotNull('came_on')->latest('came_on')->limit(20)->get()->map(fn ($p) => (int) $p->ordered_on->diffInDays($p->came_on));

        return $list->count() < 3 ? null : (int) ceil($list->sort()->values()[(int) floor(0.8 * ($list->count() - 1))]);
    }
}
