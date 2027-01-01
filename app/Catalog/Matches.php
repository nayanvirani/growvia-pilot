<?php

namespace App\Catalog;

use App\Models\Product;
use App\Models\SetPart;
use App\Support\UserError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One product that is for sale in several places, and sets made of several products. */
class Matches
{
    /** Products looked at for suggestions. More would make the page slow. */
    private const MOST = 3000;

    private const ALIKE = 0.6;

    public static function key(Product $p): int
    {
        return $p->same_as ?? $p->id;
    }

    /** The same product in every place, this one included. */
    public static function of(Product $p): Builder
    {
        return Product::where(fn ($q) => $q->where('id', self::key($p))->orWhere('same_as', self::key($p)));
    }

    /** Each product once: those that were matched with another one are left out. */
    public static function once(Builder $q): Builder
    {
        return $q->whereNull('products.same_as');
    }

    /**
     * Listings that are probably the same product as one in another place.
     *
     * @return list<array{a: array, b: array, why: string, sure: bool}>
     */
    public static function suggest(): array
    {
        $all = Product::with('store:id,name,platform,status')->where('status', 'active')->whereHas('store', fn ($q) => $q->where('status', 'connected')->where('platform', '!=', 'web'))->orderBy('id')->limit(self::MOST)->get(['id', 'store_id', 'title', 'sku', 'images', 'same_as']);
        $places = $all->groupBy(self::key(...))->map(fn ($g) => $g->pluck('store_id')->all());
        $sets = SetPart::distinct()->pluck('product_id')->flip();
        $code = fn (?string $s) => mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', (string) $s));
        $found = [];
        $used = [];
        $add = function (Product $a, Product $b, string $why, bool $sure) use (&$found, &$used, $places, $sets) {
            [$ka, $kb] = [self::key($a), self::key($b)];
            // One place cannot hold the same product twice, and each product is suggested once at a time.
            if ($ka === $kb || isset($used[$ka]) || isset($used[$kb]) || isset($sets[$a->id]) || isset($sets[$b->id]) || array_intersect($places[$ka], $places[$kb])) {
                return;
            }
            $used[$ka] = $used[$kb] = true;
            $show = fn (Product $p) => $p->only(['id', 'title', 'sku']) + ['store' => $p->store->name, 'image' => $p->images[0] ?? null];
            $found[] = ['a' => $show($a), 'b' => $show($b), 'why' => $why, 'sure' => $sure];
        };
        $pairs = function (Collection $groups, string $why, bool $sure) use ($add) {
            foreach ($groups as $key => $group) {
                for ($i = 1; $key !== '' && $i < count($group); $i++) {
                    $add($group[0], $group[$i], $why, $sure);
                }
            }
        };
        $pairs($all->filter(fn ($p) => mb_strlen($code($p->sku)) >= 3)->groupBy(fn ($p) => $code($p->sku)), 'Same code', true);
        $pairs($all->filter(fn ($p) => $p->images)->groupBy(fn ($p) => $p->images[0]), 'Same picture', true);

        // Names are compared only with products that share a rare word.
        $words = $all->mapWithKeys(fn ($p) => [$p->id => array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($p->title)), fn ($w) => mb_strlen($w) > 2 || is_numeric($w))))]);
        $with = [];
        foreach ($words as $id => $list) {
            foreach ($list as $w) {
                $with[$w][] = $id;
            }
        }
        $byId = $all->keyBy('id');
        foreach ($all as $p) {
            $best = [self::ALIKE, null];
            $near = [];
            foreach ($words[$p->id] as $w) {
                if (count($with[$w]) <= 60) {
                    foreach ($with[$w] as $id) {
                        $near[$id] = ($near[$id] ?? 0) + 1;
                    }
                }
            }
            foreach ($near as $id => $shared) {
                if ($id > $p->id && $byId[$id]->store_id !== $p->store_id && $shared > 1) {
                    $alike = count(array_intersect($words[$p->id], $words[$id])) / max(1, count(array_unique([...$words[$p->id], ...$words[$id]])));
                    if ($alike >= $best[0]) {
                        $best = [$alike, $byId[$id]];
                    }
                }
            }
            $best[1] && $add($p, $best[1], 'Similar name', false);
        }

        return array_slice($found, 0, 100);
    }

    public static function join(Product $a, Product $b): void
    {
        DB::transaction(function () use ($a, $b) {
            $group = Product::whereIn('id', [$a->id, $b->id])->lockForUpdate()->get();
            [$first, $second] = [self::key($group->find($a->id)), self::key($group->find($b->id))];
            if ($first === $second) {
                return;
            }
            $both = Product::where(fn ($q) => $q->whereIn('id', [$first, $second])->orWhereIn('same_as', [$first, $second]))->get(['id', 'store_id', 'unit_cost', 'currency']);
            if ($both->pluck('store_id')->duplicates()->isNotEmpty()) {
                throw new UserError('Both are for sale in the same place, so they are two different products there.');
            }
            // Without touching updated_at: the listings themselves did not change.
            Product::whereIn('id', $both->pluck('id'))->where('id', '!=', $first)->toBase()->update(['same_as' => $first]);
            if ($known = $both->whereNotNull('unit_cost')->sortBy(fn ($p) => $p->id === $first ? 0 : 1)->first()) {
                Product::whereIn('id', $both->whereNull('unit_cost')->where('currency', $known->currency)->pluck('id'))->toBase()->update(['unit_cost' => $known->unit_cost]);
            }
        });
    }

    /** Takes one listing out. If the others were joined through it, the next one holds them together. */
    public static function part(Product $p): void
    {
        DB::transaction(function () use ($p) {
            if ($p->same_as) {
                Product::whereKey($p->id)->toBase()->update(['same_as' => null]);

                return;
            }
            self::release([$p->id]);
        });
    }

    /** Before products disappear: the rest of each group stays together. */
    public static function release(array $ids): void
    {
        foreach (Product::whereIn('same_as', $ids)->whereNotIn('id', $ids)->orderBy('id')->get(['id', 'same_as'])->groupBy('same_as') as $rest) {
            $next = $rest->shift()->id;
            Product::whereKey($next)->toBase()->update(['same_as' => null]);
            Product::whereIn('id', $rest->pluck('id'))->toBase()->update(['same_as' => $next]);
        }
    }

    /** A cost counts in every place, and in the sets that hold the product. */
    public static function spreadCost(array $ids): void
    {
        $products = Product::whereIn('id', $ids)->get(['id', 'same_as', 'unit_cost', 'currency']);
        foreach ($products as $p) {
            self::of($p)->where('id', '!=', $p->id)->where('currency', $p->currency)->toBase()->update(['unit_cost' => $p->unit_cost]);
        }
        $keys = $products->map(self::key(...));
        $everywhere = Product::whereIn('id', $keys)->orWhereIn('same_as', $keys)->pluck('id');
        foreach (SetPart::whereIn('part_id', $everywhere)->distinct()->pluck('product_id') as $set) {
            self::costOfSet($set);
        }
    }

    /** @param list<array{id: int, quantity: int}> $parts An empty list makes it a normal product again */
    public static function saveSet(Product $set, array $parts): void
    {
        $ids = array_column($parts, 'id');
        if (in_array($set->id, $ids, true) || Product::whereIn('id', $ids)->count() !== count(array_unique($ids)) || count($ids) !== count(array_unique($ids))) {
            throw new UserError('Choose each product once. A set cannot hold itself.');
        }
        if (SetPart::whereIn('product_id', $ids)->exists() || SetPart::where('part_id', $set->id)->exists()) {
            throw new UserError('A set cannot be part of another set.');
        }
        DB::transaction(function () use ($set, $parts) {
            SetPart::where('product_id', $set->id)->delete();
            foreach ($parts as $p) {
                SetPart::create(['product_id' => $set->id, 'part_id' => $p['id'], 'quantity' => $p['quantity']]);
            }
            $parts && self::costOfSet($set->id);
        });
    }

    private static function costOfSet(int $id): void
    {
        $parts = SetPart::with('part:id,unit_cost,currency')->where('product_id', $id)->get();
        $set = Product::find($id, ['id', 'currency']);
        if ($set && ! $parts->contains(fn ($p) => $p->part->unit_cost === null || $p->part->currency !== $set->currency)) {
            Product::whereKey($id)->toBase()->update(['unit_cost' => round($parts->sum(fn ($p) => $p->quantity * (float) $p->part->unit_cost), 2)]);
        }
    }

    /** What a set holds, and how many whole sets the stock is enough for. */
    public static function set(Product $p): ?array
    {
        $parts = SetPart::with('part:id,title,stock')->where('product_id', $p->id)->get();

        return $parts->isEmpty() ? null : [
            'parts' => $parts->map(fn ($x) => ['id' => $x->part_id, 'title' => $x->part->title, 'quantity' => $x->quantity, 'stock' => $x->part->stock])->all(),
            'enough_for' => $parts->contains(fn ($x) => $x->part->stock === null) ? null : max(0, $parts->min(fn ($x) => intdiv($x->part->stock, $x->quantity))),
        ];
    }
}
