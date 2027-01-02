<?php

namespace App\Growth;

use App\Approvals\Approvals;
use App\Catalog\Matches;
use App\Models\Approval;
use App\Models\Product;
use App\Models\Task;
use App\Models\Tenant;
use App\Platform\Features;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Str;

/** One new price for the same product in many places, with one answer for all of them. */
class Everywhere
{
    /** @return list<array> Where the product is sold, and how a new price gets there */
    public static function places(Product $p, Tenant $tenant): array
    {
        $on = Features::on('prices', $tenant);

        return Matches::of($p)->where('status', 'active')->with('store:id,name,platform,mode,status')->orderBy('id')->get()->filter(fn ($x) => $x->store)->map(fn ($x) => $x->only(['id', 'title', 'price', 'currency']) + ['store' => $x->store->name, 'how' => match (true) {
            $x->currency !== $p->currency => 'currency', $x->variants > 1 || ! empty($x->options) => 'variants', $on && Markets::takes($x->store, 'prices') && $x->store->status !== 'disconnected' => 'self', default => 'hand'
        }])->values()->all();
    }

    /**
     * When one place fails, the others stay as they are and the person is told.
     *
     * @param  list<int>  $ids
     * @return array{asked: int, by_hand: int, left: list<string>}
     */
    public static function price(Product $p, float $price, array $ids, Tenant $tenant, Approvals $approvals, int $user): array
    {
        [$asked, $hand, $left] = [[], [], []];
        foreach (self::places($p, $tenant) as $x) {
            if (! in_array($x['id'], $ids, true) || (float) $x['price'] === round($price, 2)) {
                continue;
            }
            if ($x['how'] === 'currency') {
                $left[] = "{$x['store']}: this place has another currency.";
            } elseif ($x['how'] !== 'self') {
                $hand[] = "{$x['store']}: {$x['currency']} ".number_format((float) $x['price'], 2).' to '.number_format($price, 2).($x['how'] === 'variants' ? ' (it has variants, so check each one)' : '');
            } else {
                try {
                    $asked[] = $approvals->price(Product::findOrFail($x['id']), $price, $user, 'The same price everywhere')->id;
                } catch (UserError $e) {
                    $left[] = "{$x['store']}: {$e->getMessage()}";
                }
            }
        }
        if (! $asked && ! $hand) {
            throw new UserError($left[0] ?? 'Choose at least one place with another price.');
        }
        if (count($asked) > 1) {
            Approval::whereIn('id', $asked)->update(['bundle' => Str::random(16)]);
        }
        if ($hand) {
            Task::create(['type' => 'price', 'title' => mb_substr("Change the price by hand: {$p->title}", 0, 250), 'details' => implode("\n", $hand), 'link' => "/products/{$p->id}"]);
        }
        Audit::log('price.everywhere', $p->title, ['asked' => count($asked), 'by_hand' => count($hand)]);

        return ['asked' => count($asked), 'by_hand' => count($hand), 'left' => $left];
    }
}
