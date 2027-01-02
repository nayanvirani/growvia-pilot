<?php

namespace App\Growth;

use App\Approvals\Approvals;
use App\Catalog\Prices;
use App\Models\Idea;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Scenario;
use App\Models\Task;
use App\Models\Tenant;
use App\Platform\Features;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;

/**
 * What a change could mean in a month, as three outcomes instead of one. Nothing here changes the shop.
 * After 30 days a started one is compared with what really happened. Arithmetic only, no AI.
 */
class Scenarios
{
    public const KINDS = ['price' => 'Price', 'ads' => 'Ad budget', 'delivery' => 'Delivery', 'launch' => 'New product', 'country' => 'New country'];

    public const MOST = 100;

    private const DAYS = 30;

    /** More money for an ad brings less for each coin. 1 would mean: twice the money, twice the sales. */
    public const POWER = ['low' => 0.5, 'likely' => 0.75, 'high' => 0.95];

    /**
     * @return array{missing: ?array{text: string, link: string}, title: string, product: ?array, result: ?array, currency: string}
     */
    public static function count(string $kind, array $in, Tenant $tenant): array
    {
        $r = Prices::rules($tenant);
        $p = isset($in['product']) ? Product::with('store:id,platform,mode,status')->findOrFail($in['product']) : null;
        $out = ['missing' => null, 'title' => self::KINDS[$kind], 'product' => $p?->only(['id', 'title', 'currency', 'price', 'unit_cost']), 'result' => null, 'currency' => $r['currency']];
        $no = fn (string $text, string $link = '/products/prices') => ['missing' => ['text' => $text, 'link' => $link]] + $out;
        if ($tenant->pricing === null) {
            return $no('Enter your fees once. Then every “what if” can be counted.');
        }
        if ($p && $p->currency !== $r['currency']) {
            return $no('Your fees are in another currency than this product, so it cannot be counted.');
        }
        if ($p && ($p->unit_cost === null || ! $p->price)) {
            return $no('Enter what one piece of this product costs you.');
        }
        $b = ShopModel::basis($tenant);
        if (in_array($kind, ['ads', 'delivery'], true) && $b['stays'] === null) {
            return $no('Enter what your products cost you, for at least half of your sales.');
        }
        $done = match ($kind) {
            'price' => self::price($p, $in, $r), 'ads' => self::ads($in, $b), 'delivery' => self::delivery($in, $b, $r), 'launch' => self::launch($in, $r, $tenant), 'country' => self::country($p, $in, $r),
        };

        return isset($done['no']) ? $no(...$done['no']) : ['title' => $done['title'], 'result' => array_diff_key($done, ['title' => 1])] + $out;
    }

    /** Puts the three outcomes in order: the worst is always the first. */
    private static function cases(array $cases): array
    {
        usort($cases, fn ($a, $b) => $a['left'] <=> $b['left']);
        $cases = array_map(fn ($c) => array_map(fn ($v) => round($v), $c), $cases);

        return ['low' => $cases[0], 'likely' => $cases[1], 'high' => $cases[2]];
    }

    private static function used(string $name, string $value, string $from): array
    {
        return compact('name', 'value', 'from');
    }

    private static function amount(float $v, string $currency): string
    {
        return $currency.' '.number_format($v, $v != round($v) && abs($v) < 100 ? 2 : 0);
    }

    /** Pieces in 30 days, as the average of three months. A younger product counts from its first sale. */
    private static function pieces(Product $p): float
    {
        $row = OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays(90))->selectRaw('SUM(quantity) as n, MIN(placed_at) as first')->toBase()->first();

        return $row->n ? $row->n * self::DAYS / max(self::DAYS, min(90, (int) now()->parse($row->first)->diffInDays(now()) + 1)) : 0;
    }

    private static function price(Product $p, array $in, array $r): array
    {
        $n = self::pieces($p);
        if ($n < 1) {
            return ['no' => ['This product has too few sales to count with. It needs some in the last three months.', "/products/{$p->id}"]];
        }
        $a = fn (float $v) => self::amount($v, $r['currency']);
        [$old, $new, $cost] = [(float) $p->price, (float) $in['price'], (float) $p->unit_cost];
        if (round($new, 2) === round($old, 2)) {
            throw new UserError('Enter a price that is different from the one now.');
        }
        $known = ShopModel::reaction();
        $each = Prices::left($new, $cost, $r);
        $case = function (float $strong) use ($n, $new, $old, $known, $each) {
            $pieces = $n * min(3, max(0, ($new / $old) ** ($known['e'] * $strong)));

            return ['left' => $pieces * $each, 'pieces' => $pieces];
        };
        // A dearer price is worst when buyers react strongly, a lower one when they hardly notice it.
        $cases = self::cases([$case(0.4), $case(1), $case(2)]);
        $now = Prices::left($old, $cost, $r);
        $shops = Ideas::measure(new Idea(['name' => $p->title, 'cost' => $cost]), app(TenantContext::class)->tenant());
        $stock = $p->stock !== null && $cases['likely']['pieces'] > $p->stock ? ["Your stock of {$p->stock} pieces is not enough for a month."] : [];

        return ['title' => "{$p->title}: {$a($old)} to {$a($new)}", 'now' => ['left' => round($now * $n), 'pieces' => round($n)], ...$cases, 'money' => 0, 'undo' => 'Yes, at once. Reviews and rank may take longer.',
            'trust' => $known['n'] >= 5 ? 'high' : ($known['n'] >= 2 ? 'medium' : 'low'), 'trust_why' => 'Costs and fees are yours. '.($known['n'] ? 'How buyers react comes from '.($known['n'] === 1 ? 'only 1 earlier price change.' : "{$known['n']} earlier price changes.") : 'How buyers react is an assumption: 10% dearer, 10% fewer pieces.'),
            'even' => $each <= 0 ? 'You would lose money with every piece.' : 'It is better than now from '.(int) ceil(round(max(0, $now * $n) / $each, 6)).' pieces a month on.', 'loses' => $each <= 0,
            'used' => [self::used('Pieces in a month', (string) round($n), 'Your orders, average of 3 months'), self::used('What it costs you', $a($cost), 'You entered it'), self::used('Fees', "{$r['fee_percent']}%".($r['fee_fixed'] ? " and {$a($r['fee_fixed'])}" : ''), 'You entered it'), self::used('Delivery', $a($r['shipping']), 'You entered it'), self::used('How buyers react', '10% dearer: about '.round(100 * (1 - 1.1 ** $known['e'])).'% fewer pieces', $known['n'] ? 'Your earlier price changes' : 'Assumption')],
            'risks' => [...($shops['shops'] && $shops['low'] !== null ? ["Similar products in shops you watch cost {$a($shops['low'])}".($shops['high'] > $shops['low'] ? " to {$a($shops['high'])}" : '').'.'] : []), ...$stock], 'unknown' => ['What a new price does to your place in a marketplace or in Google.'],
            'can' => Features::on('prices', app(TenantContext::class)->tenant()) && Markets::takes($p->store, 'prices') && $p->store->status !== 'disconnected' && $p->variants <= 1 && ! $p->options];
    }

    private static function ads(array $in, array $b): array
    {
        $c = $b['currency'];
        $a = fn (float $v) => self::amount($v, $c);
        $rows = app(Budget::class)->rows($c)->where('source', $in['source'] ?? '');
        $spend = $rows->sum('spend');
        if (! $spend || ! $rows->sum('sales')) {
            return ['no' => ['This place reports no sales of its ads, so more or less money cannot be counted.', '/campaigns/ads']];
        }
        $sales = $rows->sum('sales');
        $new = (float) $in['amount'];
        $case = function (float $power) use ($spend, $sales, $new, $b) {
            $s = $new > 0 ? $sales * ($new / $spend) ** $power : 0;

            return ['left' => $s * $b['stays'] - $new, 'sales' => $s];
        };
        $name = $rows->first()['from'];

        return ['title' => "{$name} ads: {$a($spend)} to {$a($new)} a month", 'now' => ['left' => round($sales * $b['stays'] - $spend), 'sales' => round($sales)], ...self::cases(array_map($case, array_values(self::POWER))), 'money' => round(max(0, $new - $spend)), 'undo' => 'Yes, at once. Ads need some days to learn again.',
            'trust' => $new > 2 * $spend || $new < $spend / 2 ? 'low' : 'medium', 'trust_why' => 'The platform counts its own sales, and the same order can be counted twice.', 'even' => null, 'loses' => false,
            'used' => [self::used('Spent in 30 days', $a($spend), "{$name} figures"), self::used('Sales from it', $a($sales), "{$name} figures"), self::used('Stays of each sale before ads', round(100 * $b['stays']).'%', 'Your costs and fees'), self::used('Twice the money', 'brings '.round(2 ** self::POWER['low'], 1).' to '.round(2 ** self::POWER['high'], 1).' times the sales', 'Assumption')],
            'risks' => $new > 1.25 * $spend ? ['A big step at once often costs more for each sale. Go up in small steps.'] : [], 'unknown' => ['What others will pay for the same places.'], 'can' => false];
    }

    private static function delivery(array $in, array $b, array $r): array
    {
        $c = $b['currency'];
        $a = fn (float $v) => self::amount($v, $c);
        [$fee, $from] = [(float) $in['fee'], (float) $in['from']];
        $month = fn () => Order::whereNotIn('status', Order::LOST)->where('currency', $c)->where('placed_at', '>=', now()->subDays(90));
        $n = $month()->count();
        if ($n < 30) {
            return ['no' => ['This needs at least 30 orders in the last three months.', '/connect']];
        }
        $over = $month()->where('total', '>=', $from)->count() / 3;
        $near = $month()->where('total', '<', $from)->where('total', '>=', 0.6 * $from);
        [$close, $gap] = [(clone $near)->count() / 3, $from - (float) ($near->avg('total') ?? $from)];
        $sales = (float) $month()->sum('total') / 3;
        $each = $sales / ($n / 3);
        $now = $sales * $b['stays'];
        // What is known: how many orders stop paying for delivery. What is not: how many buyers add something, or come because of it.
        $case = function (float $adds, float $more) use ($now, $over, $close, $gap, $fee, $b, $n, $each) {
            $won = $close * $adds * ($gap * $b['stays'] - $fee) + $n / 3 * $more * ($each * $b['stays']);

            return ['left' => $now - $over * $fee + $won, 'orders' => $n / 3 * (1 + $more)];
        };

        return ['title' => "Free delivery from {$a($from)}", 'now' => ['left' => round($now), 'orders' => round($n / 3)], ...self::cases([$case(0.05, 0), $case(0.15, 0.02), $case(0.3, 0.06)]), 'money' => 0, 'undo' => 'Yes, but buyers notice when it ends.', 'trust' => 'low', 'trust_why' => 'Your orders are known. How many buyers add something is an assumption.',
            'even' => null, 'loses' => false, 'used' => [self::used('Orders in a month', (string) round($n / 3), 'Your orders, average of 3 months'), self::used("Orders from {$a($from)}", (string) round($over), 'Your orders'), self::used('Orders a little below it', (string) round($close), 'Your orders'), self::used('Buyers pay today', $a($fee), 'You entered it'), self::used('Of those a little below, add something', '5 to 30 of 100', 'Assumption'), self::used('More orders', '0 to 6 of 100', 'Assumption')],
            'risks' => $over > 0.7 * $n / 3 ? ['Most orders already reach this amount. They would only stop paying for delivery.'] : [], 'unknown' => ['Whether your delivery company raises its price.'], 'can' => false];
    }

    private static function launch(array $in, array $r, Tenant $tenant): array
    {
        $a = fn (float $v) => self::amount($v, $r['currency']);
        [$price, $cost, $order, $ads] = [(float) $in['price'], (float) $in['cost'], (int) $in['pieces'], (float) ($in['ads'] ?? 0)];
        $sold = OrderItem::sold()->where('placed_at', '>=', now()->subDays(90))->whereNotNull('product_ref')->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, SUM(quantity) as n')->toBase()->get()->map(fn ($x) => $x->n / 3)->sort()->values();
        $few = count($sold) < 5;
        if ($few && empty($in['expect'])) {
            return ['no' => ['Fewer than 5 of your products sold something in three months. Enter how many pieces you expect in a month.', '/connect']];
        }
        $at = fn (float $part) => (float) $sold[(int) floor($part * (count($sold) - 1))];
        $e = empty($in['expect']) ? null : (float) $in['expect'];
        $pieces = $e !== null ? [0.3 * $e, 0.8 * $e, 1.3 * $e] : [$at(0.2), $at(0.5), $at(0.8)];
        $each = Prices::left($price, $cost, $r);
        $cases = self::cases(array_map(fn ($n) => ['left' => min($n, $order) * $each - $ads, 'pieces' => min($n, $order)], $pieces));
        $money = $order * $cost;
        $back = $each + $cost; // What one sold piece brings back of the money paid first.
        $pack = $tenant->outlook['pack'] ?? null;

        return ['title' => "New: {$in['name']}", 'now' => ['left' => 0, 'pieces' => 0], ...$cases, 'money' => round($money + $ads), 'undo' => 'No, the pieces stay with you.', 'trust' => 'low', 'trust_why' => $e !== null ? 'The pieces are your own guess. Most new products sell less than hoped.' : 'The pieces come from your other products. A new one can be very different.',
            'even' => $each <= 0 ? 'You would lose money with every piece.' : ($back > 0 && $cases['likely']['pieces'] > 0 ? 'The first order is paid back after about '.(int) ceil($money / $back).' pieces, likely in '.self::months($money / $back / max(1, $cases['likely']['pieces'])).'.' : null), 'loses' => $each <= 0,
            'used' => [self::used('Stays of each piece', $a($each), 'Your price, cost and fees'), self::used('Pieces in a month', round($pieces[0]).' to '.round($pieces[2]), $e !== null ? '30 to 130% of what you expect' : 'Your other products, without the best and the weakest'), self::used('First order', "{$order} pieces, {$a($money)}", 'You entered it'), self::used('Ads in a month', $a($ads), 'You entered it')],
            'risks' => array_values(array_filter([$order > 3 * $pieces[1] ? 'This order may last longer than three months. Ask for a smaller first one.' : null, $pack && $pack / 3 < $pieces[2] / self::DAYS ? 'In a good month this fills much of what your team can pack.' : null])), 'unknown' => ['Whether buyers want it. A small test shows more than any calculation.'], 'can' => false];
    }

    private static function months(float $m): string
    {
        return $m < 1.5 ? 'about a month' : ($m > 24 ? 'more than 2 years' : 'about '.round($m).' months');
    }

    private static function country(Product $p, array $in, array $r): array
    {
        $a = fn (float $v) => self::amount($v, $r['currency']);
        $n = (int) Order::whereNotIn('status', Order::LOST)->where('country', $in['country'])->where('placed_at', '>=', now()->subDays(180))->count();
        $real = $n >= 6;
        if (! $real && empty($in['expect'])) {
            return ['no' => ["Only {$n} orders came from there in 6 months. Enter how many pieces you expect in a month.", '/analytics/buyers']];
        }
        $price = (float) $in['price'];
        $cost = (float) $p->unit_cost;
        // The delivery there takes the place of the usual one, and duty is paid by the shop.
        $each = Prices::left($price, $cost, ['shipping' => (float) $in['delivery'], 'tax' => 0] + $r) - $price * (float) ($in['duty'] ?? 0) / 100;
        $e = empty($in['expect']) ? $n / 6 : (float) $in['expect'];
        $pieces = empty($in['expect']) ? [0.6 * $e, $e, 1.6 * $e] : [0.2 * $e, 0.7 * $e, 1.2 * $e];
        $once = (float) ($in['once'] ?? 0);

        return ['title' => "{$p->title} in ".(AdStart::COUNTRIES[$in['country']][0] ?? $in['country']), 'now' => ['left' => 0, 'pieces' => 0], ...self::cases(array_map(fn ($x) => ['left' => $x * $each, 'pieces' => $x], $pieces)), 'money' => round($once), 'undo' => 'Yes. What you paid for papers and tests is gone.', 'trust' => $real ? 'medium' : 'low', 'trust_why' => $real ? "{$n} orders came from there in 6 months." : 'Nearly nobody bought from there yet. The pieces are your own guess.',
            'even' => $each <= 0 ? 'You would lose money with every piece.' : ($once > 0 ? 'What you pay once is back after about '.(int) ceil($once / $each).' pieces.' : null), 'loses' => $each <= 0,
            'used' => [self::used('Price there', $a($price), 'You entered it'), self::used('What it costs you', $a($cost), 'You entered it'), self::used('Delivery there', $a((float) $in['delivery']), 'You entered it'), self::used('Duty and the like', (float) ($in['duty'] ?? 0).'%', 'You entered it'), self::used('Stays of each piece', $a($each), 'Counted'), self::used('Pieces in a month', round($pieces[0], 1).' to '.round($pieces[2], 1), empty($in['expect']) ? 'Your orders from there' : '20 to 120% of what you expect')],
            'risks' => ['Parcels that come back from another country often cost more than the product.'], 'unknown' => ['Which papers, labels and taxes apply. Ask your customs office or an export adviser.'], 'can' => false];
    }

    public static function save(string $kind, array $in, Tenant $tenant, int $user): Scenario
    {
        $c = self::count($kind, $in, $tenant);
        if ($c['missing']) {
            throw new UserError($c['missing']['text']);
        }
        if (Scenario::count() >= self::MOST) {
            throw new UserError('You have '.self::MOST.' saved ones. Delete some first.');
        }
        $s = Scenario::create(['kind' => $kind, 'title' => mb_substr($c['title'], 0, 250), 'product_id' => $c['product']['id'] ?? null, 'input' => $in, 'result' => $c['result'], 'currency' => $c['currency'], 'user_id' => $user])->refresh();
        Audit::log('scenario.saved', $s->title);

        return $s;
    }

    /** From here on it is real. A price goes to the approvals when the shop takes it, everything else becomes a task. */
    public static function start(Scenario $s, Approvals $approvals, int $user): string
    {
        if ($s->status !== 'saved') {
            throw new UserError('This one was already started.');
        }
        $p = $s->product;
        if ($s->kind === 'price' && ! $p) {
            throw new UserError('This product is gone.');
        }
        $asks = $s->kind === 'price' && $s->result['can'];
        if ($asks) {
            $approvals->price($p, (float) $s->input['price'], $user, 'Tried under “What if”');
        } else {
            Task::create(['type' => 'scenario', 'title' => mb_substr("Do it: {$s->title}", 0, 250), 'details' => 'You tried this under “What if”. We look at it again in 30 days.', 'link' => $s->kind === 'ads' ? '/campaigns/budget' : ($p ? "/products/{$p->id}" : '/what-if/saved')]);
        }
        $s->update(['status' => 'started', 'started_on' => now()->toDateString(), 'check_on' => now()->addDays(self::DAYS + 1)->toDateString()]);
        Audit::log('scenario.started', $s->title);

        return $asks ? 'approval' : 'task';
    }

    /** Compares what was said with what happened, where that can be measured. The rest asks the owner. */
    public static function check(Tenant $tenant): int
    {
        $n = 0;
        foreach (Scenario::where('status', 'started')->whereNull('note')->where('check_on', '<=', now()->toDateString())->with('product')->limit(50)->get() as $s) {
            $after = self::happened($s, $tenant);
            [$low, $high] = [$s->result['low']['left'], $s->result['high']['left']];
            $s->update($after === null ? ['note' => 'This cannot be measured here. Please say how it went.'] : ['status' => 'done', 'after' => round($after, 2), 'came' => $after < $low ? 'less' : ($after > $high ? 'more' : 'in'), 'note' => 'Other things may have played a part.']);
            $n++;
        }
        if ($n) {
            Audit::alert($n === 1 ? 'A “what if” is 30 days old. See what really happened.' : "{$n} “what ifs” are 30 days old. See what really happened.", 'info', '/what-if/saved');
        }

        return $n;
    }

    private static function happened(Scenario $s, Tenant $tenant): ?float
    {
        $r = Prices::rules($tenant);
        $p = $s->product;
        if (in_array($s->kind, ['price', 'country'], true)) {
            if (! $p || $p->unit_cost === null || $s->currency !== $r['currency']) {
                return null;
            }
            $row = OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', $s->started_on)->where('placed_at', '<', $s->started_on->copy()->addDays(self::DAYS))
                ->when($s->kind === 'country', fn ($q) => $q->where('country', $s->input['country']))->selectRaw('SUM(quantity) as n, SUM(order_items.total) as total')->toBase()->first();
            if (! $row->n) {
                return 0.0;
            }
            $price = $row->total > 0 ? $row->total / $row->n : (float) $p->price;
            $abroad = $s->kind === 'country' ? ['shipping' => (float) $s->input['delivery'], 'tax' => 0] : [];

            return $row->n * (Prices::left($price, (float) $p->unit_cost, $abroad + $r) - ($abroad ? $price * (float) ($s->input['duty'] ?? 0) / 100 : 0));
        }
        if ($s->kind === 'ads') {
            $rows = app(Budget::class)->rows($s->currency)->where('source', $s->input['source']);
            $stays = ShopModel::basis($tenant)['stays'];

            return $rows->isEmpty() || $stays === null ? null : $rows->sum('sales') * $stays - $rows->sum('spend');
        }

        return null;
    }

    public static function judge(Scenario $s, string $came): void
    {
        if ($s->status === 'saved') {
            throw new UserError('Start it first. Then you can say how it went.');
        }
        $s->update(['status' => 'done', 'came' => $came, 'note' => $s->after === null ? null : $s->note]);
        Audit::log('scenario.judged', $s->title, ['came' => $came]);
    }
}
