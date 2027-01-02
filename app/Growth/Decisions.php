<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\Decision;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Task;
use App\Models\Tenant;
use App\Reports\Forecast;
use App\Support\Audit;
use App\Support\UserError;

/** Options side by side, what somebody chose, and 30 days later what came of it. Arithmetic only: no AI decides or sees a cost. */
class Decisions
{
    /** Days until we look what came of it. */
    public const CHECK = 30;

    /** Less than this is chance, not a result. */
    private const CLEAR = 10;

    /** @return array{product: ?array, about: string, options: list<array>, suggestion: ?string, notes: list<string>, missing: ?string} */
    public static function help(Product $p, string $about, Tenant $tenant, bool $money = true): array
    {
        $out = ['product' => $p->only(['id', 'title', 'currency']), 'about' => $about, 'options' => [], 'suggestion' => null, 'notes' => [], 'missing' => null];
        $r = Prices::rules($tenant);
        $out['missing'] = match (true) {
            $tenant->pricing === null => 'Enter your fees first. Then the options can be counted.', $p->currency !== $r['currency'] => 'Your fees are in another currency than this product.',
            $p->unit_cost === null || ! $p->price => 'Enter what one piece costs you. Then the options can be counted.', default => null,
        };
        if ($out['missing']) {
            return $out;
        }
        $f = Forecast::products($tenant, 1000);
        $i = array_find($f['items'], fn ($x) => $x['id'] === $p->id || $x['id'] === $p->same_as);
        if (! $i) {
            $out['missing'] = 'There are too few sales of this product for a forecast. It needs 8 weeks of orders and at least 5 pieces.';

            return $out;
        }
        [$out['options'], $out['notes']] = $about === 'price' ? self::prices($p, $i, $r) : self::stock($p, $i, $f['lead'], $r);
        $cash = $money ? Cash::plan($tenant) : ['lowest' => null];
        $room = $cash['lowest'] && $cash['currency'] === $p->currency ? $cash['lowest']['low'] - $cash['least'] : null;
        $possible = array_filter($out['options'], fn ($o) => $room === null || $o['money'] <= max(0, $room));
        if (count($possible) < count($out['options'])) {
            $out['notes'][] = 'An option that needs more money than your bank account can carry is not suggested.';
        }
        // The careful case counts almost as much as the likely one.
        usort($possible, fn ($a, $b) => 0.6 * $b['likely'] + 0.4 * $b['bad'] <=> 0.6 * $a['likely'] + 0.4 * $a['bad']);
        $out['suggestion'] = $possible[0]['name'] ?? null;

        return $out;
    }

    /** What ordering more pieces brings until the delivery after this one. */
    private static function stock(Product $p, array $i, int $lead, array $r): array
    {
        $each = Prices::left((float) $p->price, (float) $p->unit_cost, $r);
        $have = $i['stock'] ?? 0;
        $days = $lead + 60; // What is ordered now arrives after the lead time and is then sold for 60 days.
        $extra = function (int $order, int $month) use ($have, $lead, $days) {
            $per = $month / 30;
            $at = max(0, $have - $per * $lead); // Still there when the new ones come.

            return max(0, min($order, $per * ($days - $lead) - $at));
        };
        $one = max(1, (int) ceil($i['likely'] * ($lead + 30) / 30) - $have);
        $make = function (string $name, int $order, string $undo) use ($extra, $i, $each, $p, $lead) {
            $bad = $extra($order, $i['low']);

            return ['name' => $name, 'likely' => round($extra($order, $i['likely']) * $each), 'bad' => round($bad * $each), 'money' => round($order * $p->unit_cost), 'ready' => $order ? "In {$lead} days" : 'Nothing comes', 'undo' => $undo, 'left' => (int) round(max(0, $order - $bad))];
        };

        return [[$make("Order {$one} pieces", $one, 'no'), $make('Order '.(2 * $one).' pieces', 2 * $one, 'no'), $make('Order nothing now', 0, 'yes')], array_values(array_filter([
            "“Brings” is what stays after cost and fees, counted for {$days} days.", "New pieces need {$lead} days. You can change that under Forecast.", $i['stock'] === null ? 'The stock is not known, so it counts as 0.' : null,
            "Forecast for 30 days: {$i['low']} to {$i['high']} pieces.",
        ]))];
    }

    /** Nobody knows how buyers react. So two reactions are shown: as strong as the change, and twice as strong. */
    private static function prices(Product $p, array $i, array $r): array
    {
        $now = Prices::left((float) $p->price, (float) $p->unit_cost, $r) * $i['likely'];
        $make = function (int $percent) use ($p, $i, $r, $now) {
            $price = round($p->price * (1 + $percent / 100));
            $profit = fn (float $pieces) => Prices::left($price, (float) $p->unit_cost, $r) * max(0, $pieces);
            $sides = [$profit($i['likely'] * (1 - $percent / 100)) - $now, $profit($i['likely'] * (1 - ($percent > 0 ? 2 : 0.5) * $percent / 100)) - $now];

            return ['name' => ($percent > 0 ? 'Raise' : 'Lower')." it to {$p->currency} ".number_format($price), 'likely' => round($sides[0]), 'bad' => round(min($sides)), 'money' => 0, 'ready' => 'At once', 'undo' => 'yes', 'price' => $price];
        };

        return [[$make(5), $make(10), $make(-10), ['name' => 'Keep the price', 'likely' => 0, 'bad' => 0, 'money' => 0, 'ready' => 'At once', 'undo' => 'yes']], [
            '“Brings” is what stays more or less than today, in 30 days.', 'Likely: 10% dearer sells 10% fewer pieces. If it goes badly: 20% fewer. For a lower price: 10% more, or only 5% more.', 'These reactions are an assumption. Try one price and look after 30 days.',
        ]];
    }

    /** @param array{title: string, choice: ?string, why?: ?string, key?: ?string, product_id?: ?int, options?: ?array, low?: ?float, high?: ?float, currency?: ?string, task?: bool, link?: ?string} $d */
    public static function save(array $d, int $user): Decision
    {
        $yes = $d['choice'] !== null;
        $p = isset($d['product_id']) ? Product::find($d['product_id']) : null;
        $task = $yes && ($d['task'] ?? false) ? Task::create(['type' => 'decision', 'title' => mb_substr("{$d['title']}: {$d['choice']}", 0, 250), 'details' => $d['why'] ?? null, 'link' => $d['link'] ?? null]) : null;
        $row = Decision::create(array_intersect_key($d, array_flip(['title', 'choice', 'why', 'key', 'options', 'low', 'high', 'currency'])) + [
            'product_id' => $p?->id, 'status' => $yes ? 'waiting' : 'no', 'check_on' => $yes ? now()->addDays(self::CHECK)->toDateString() : null, 'before' => $yes && $p ? self::sold($p) : null, 'task_id' => $task?->id, 'user_id' => $user,
        ]);
        Audit::log($yes ? 'decision.made' : 'decision.no', $row->title);

        return $row;
    }

    /** Sales of a product in the last 30 days. */
    private static function sold(Product $p): float
    {
        return round((float) OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays(self::CHECK))->sum('order_items.total'), 2);
    }

    /** Looks what came of decisions that are 30 days old. Something measured gets a result, the rest asks the owner. */
    public static function check(): int
    {
        $n = 0;
        foreach (Decision::where('status', 'waiting')->whereNull('after')->whereNull('note')->where('check_on', '<=', now()->toDateString())->with('product')->limit(50)->get() as $d) {
            if ($d->product && $d->before > 0) {
                $after = self::sold($d->product);
                $percent = (int) round(100 * ($after - $d->before) / $d->before);
                $d->update(['after' => $after, 'status' => 'done', 'result' => $percent >= self::CLEAR ? 'better' : ($percent <= -self::CLEAR ? 'worse' : 'same'),
                    'note' => abs($percent) < self::CLEAR ? 'The product sells about the same as before.' : 'The product sells '.abs($percent).'% '.($percent > 0 ? 'more' : 'less').' than in the 30 days before. Other things may have played a part.']);
            } else {
                $d->update(['note' => 'Please say how it went.']);
            }
            $n++;
        }
        if ($n) {
            Audit::alert($n === 1 ? 'A decision is 30 days old. See what came of it.' : "{$n} decisions are 30 days old. See what came of them.", 'info', '/decisions');
        }

        return $n;
    }

    public static function judge(Decision $d, string $result): void
    {
        if (! in_array($d->status, ['waiting', 'done'], true)) {
            throw new UserError('You said no to this, so there is no result.');
        }
        $d->update(['result' => $result, 'status' => 'done', 'note' => $d->after === null ? null : $d->note]);
        Audit::log('decision.judged', $d->title, ['result' => $result]);
    }
}
