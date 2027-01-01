<?php

namespace App\Growth;

use App\Models\ListingFigure;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Collection;

/** How often products are shown, opened and bought on a marketplace. Only figures the marketplace itself gives. */
class Visibility
{
    /** Below these numbers a share is chance. */
    private const SHOWN = 200;

    private const OPENED = 50;

    private const LESS = 30;

    private const MOST = 50;

    public function overview(?int $store): array
    {
        $stores = Store::whereIn('id', ListingFigure::distinct()->select('store_id'))->orderBy('name')->get(['id', 'name', 'platform']);
        $open = $stores->firstWhere('id', $store) ?? $stores->first();
        $out = ['stores' => $stores, 'open' => $open?->id];
        if (! $open) {
            return $out + ['from' => null, 'to' => null, 'total' => null, 'products' => [], 'products_count' => 0, 'words' => [], 'words_days' => null];
        }
        [$now, $before] = $this->periods($open->id, 'product');
        [$words] = $this->periods($open->id, 'word');
        $products = $this->products($open->id, $now, $before);

        return $out + [
            'from' => $now->first()?->from->toDateString(), 'to' => $now->first()?->to->toDateString(), 'total' => $now->isEmpty() ? null : $this->total($now),
            'products' => array_slice($products, 0, self::MOST), 'products_count' => count($products),
            'words' => $words->sortByDesc(fn ($w) => $w->shown ?? $w->opened)->take(self::MOST)->map->only(['name', 'shown', 'opened', 'bought'])->values(),
            'words_days' => $words->isEmpty() ? null : ['from' => $words->first()->from->toDateString(), 'to' => $words->first()->to->toDateString()],
        ];
    }

    /** The newest report and the one before it. @return array{0: Collection, 1: Collection} */
    private function periods(int $store, string $kind): array
    {
        $q = fn () => ListingFigure::where('store_id', $store)->where('kind', $kind);
        $newest = $q()->orderByDesc('to')->orderByDesc('from')->first(['from', 'to']);
        $older = $newest ? $q()->where('to', '<', $newest->from->toDateString())->orderByDesc('to')->orderByDesc('from')->first(['from', 'to']) : null;
        $read = fn ($p) => $p ? $q()->whereDate('from', $p->from->toDateString())->whereDate('to', $p->to->toDateString())->get() : collect();

        return [$read($newest), $read($older)];
    }

    /** A figure is missing when the report has no such column. It is never shown as zero. */
    private function total(Collection $rows): array
    {
        $sum = fn (string $key) => $rows->whereNotNull($key)->isEmpty() ? null : (int) $rows->sum($key);

        return ['shown' => $sum('shown'), 'opened' => $sum('opened'), 'bought' => $sum('bought')];
    }

    private function products(int $store, Collection $now, Collection $before): array
    {
        $share = fn ($part, $of, int $least) => $part !== null && $of >= $least ? 100 * $part / $of : null;
        $middle = fn (Collection $v) => $v->filter(fn ($x) => $x !== null)->median();
        // "Weak" means less than half of what is usual in this shop on this marketplace.
        $click = $middle($now->map(fn ($r) => $share($r->opened, $r->shown, self::SHOWN)));
        $buy = $middle($now->map(fn ($r) => $share($r->bought, $r->opened, self::OPENED)));
        $known = Product::where('store_id', $store)->get(['id', 'external_id', 'sku', 'title']);
        $by = $known->keyBy('external_id')->union($known->whereNotNull('sku')->keyBy('sku'));
        $titles = $known->keyBy(fn ($p) => mb_strtolower($p->title));
        $old = $before->keyBy('name');
        $perDay = fn ($r) => $r->shown / max(1, $r->from->diffInDays($r->to) + 1);
        $rows = [];
        foreach ($now as $r) {
            $p = $by[$r->name] ?? $titles[mb_strtolower((string) $r->title)] ?? null;
            [$c, $b] = [$share($r->opened, $r->shown, self::SHOWN), $share($r->bought, $r->opened, self::OPENED)];
            $less = isset($old[$r->name]) && $r->shown !== null && $old[$r->name]->shown >= self::SHOWN ? (int) round(100 * (1 - $perDay($r) / $perDay($old[$r->name]))) : 0;
            $state = match (true) {
                $c !== null && $c < $click / 2 => 'click', $b !== null && $b < $buy / 2 => 'buy', $less >= self::LESS => 'less',
                $c === null && $b === null => 'few', default => 'good',
            };
            $rows[] = ['id' => $p?->id, 'title' => $p->title ?? $r->title ?? $r->name, 'shown' => $r->shown, 'opened' => $r->opened, 'bought' => $r->bought, 'click' => $c === null ? null : round($c, 1), 'buy' => $b === null ? null : round($b, 1), 'state' => $state, 'less' => $less];
        }
        $first = ['click' => 0, 'buy' => 0, 'less' => 0, 'good' => 1, 'few' => 2];
        usort($rows, fn ($a, $b) => [$first[$a['state']], -($a['shown'] ?? $a['opened'])] <=> [$first[$b['state']], -($b['shown'] ?? $b['opened'])]);

        return $rows;
    }
}
