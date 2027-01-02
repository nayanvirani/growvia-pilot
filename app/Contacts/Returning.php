<?php

namespace App\Contacts;

use App\Models\Basket;
use App\Models\Contact;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/** Who buys again, who may be lost and what may be used up. Worked out from the shop's own orders. */
class Returning
{
    /** Group => name and what it means. */
    public const GROUPS = [
        'best' => ['Best customers', 'At least 3 orders, the last one within 6 months'],
        'leaving' => ['May be leaving', 'They used to buy regularly, and their usual time has passed twice'],
        'new' => ['New, bought once', 'Their first order was in the last 60 days'],
        'refill' => ['Something may be used up', 'Most people buy this product again after about this time'],
        'problem' => ['Had a problem', 'They got their money back in the last 4 months'],
        'lost' => ['Have not bought for 6 months', 'The last order was 6 to 24 months ago'],
    ];

    /** Fewer customers than this say little about all of them. */
    public const ENOUGH = 30;

    private const YEARS = 3;

    private const NEWEST = 200_000;

    private const DAY = 86400;

    public static function forget(int $tenant): void
    {
        Cache::forget("returning:{$tenant}");
    }

    /** Figures only. Groups come with their size and how many may get e-mails. */
    public function overview(int $tenant): array
    {
        return Cache::remember("returning:{$tenant}", 600, function () {
            $people = $this->people();
            $groups = $this->groups($people);

            return [
                'buyers' => count($people), 'needed' => self::ENOUGH, 'unknown' => $this->orders()->whereNull('buyer')->count(), 'again' => $this->again($people), 'worth' => $this->worth($people), 'months' => $this->months($people),
                'contacts' => ['all' => Contact::count(), 'agreed' => Contact::where('status', 'subscribed')->count()],
                'groups' => array_map(fn ($key) => ['key' => $key, 'name' => self::GROUPS[$key][0], 'about' => self::GROUPS[$key][1], 'customers' => count($groups[$key]), 'agreed' => $this->agreed($groups[$key])], array_keys(self::GROUPS)),
            ];
        });
    }

    /** @return list<string> Fingerprints of the people in one group */
    public function members(string $group): array
    {
        return $this->groups($this->people())[$group] ?? [];
    }

    /** The group of one person right after an order. The long search for what may be used up is left out. */
    public function groupOf(string $buyer): string
    {
        $at = $this->orders()->where('buyer', $buyer)->orderBy('placed_at')->pluck('placed_at')->map(fn ($t) => $t->getTimestamp())->all();
        $gap = count($at) > 1 ? ($at[count($at) - 1] - $at[count($at) - 2]) / self::DAY : 0;

        return match (true) {
            $gap > 180 => 'back', count($at) >= 3 => 'best', count($at) === 1 => 'new', default => 'other',
        };
    }

    /**
     * People for whom it is time to get an automatic e-mail.
     *
     * @return list<string>
     */
    public function due(string $kind, int $days): array
    {
        $now = now();
        if ($kind === 'welcome') { // Not for imported files: those people are not new.
            return Contact::where('status', 'subscribed')->where('source', '!=', 'file')->whereBetween('consent_at', [$now->copy()->subDays($days + 3), $now->copy()->subDays($days)])->whereNotNull('buyer')->limit(5000)->pluck('buyer')->all();
        }
        if ($kind === 'basket') {
            $left = Basket::whereBetween('left_at', [$now->copy()->subDays(2), $now->copy()->subHours(4)])->limit(5000)->pluck('left_at', 'buyer');
            $bought = $this->orders()->whereIn('buyer', $left->keys())->where('placed_at', '>=', $now->copy()->subDays(3))->groupBy('buyer')->selectRaw('buyer, MAX(placed_at) as last')->toBase()->pluck('last', 'buyer');

            return $left->keys()->reject(fn ($b) => isset($bought[$b]) && CarbonImmutable::parse($bought[$b], 'UTC')->gte($left[$b]))->values()->all();
        }
        $people = $this->people();
        if ($kind === 'refill') {
            return $this->groups($people)['refill'];
        }
        $age = fn (int $at) => ($now->getTimestamp() - $at) / self::DAY;

        // A window of some days: whoever was due long before this was switched on is left alone.
        return array_values(array_map(strval(...), array_keys(array_filter($people, fn ($p) => $kind === 'thanks'
            ? count($p['at']) === 1 && $age($p['at'][0]) >= $days && $age($p['at'][0]) < $days + 3
            : $age(end($p['at'])) >= $days && $age(end($p['at'])) < $days + 14))));
    }

    private function orders()
    {
        return Order::whereNotIn('status', Order::LOST)->whereNotNull('placed_at')->where('placed_at', '>=', now()->subYears(self::YEARS));
    }

    /** @return array<string, array{at: list<int>, sums: list<array{float, string}>}> Oldest order first */
    private function people(): array
    {
        $people = [];
        $utc = new \DateTimeZone('UTC');
        foreach ($this->orders()->whereNotNull('buyer')->orderBy('buyer')->orderBy('placed_at')->limit(self::NEWEST)->toBase()->select(['buyer', 'placed_at', 'total', 'currency'])->cursor() as $o) {
            $people[$o->buyer]['at'][] = (new \DateTimeImmutable($o->placed_at, $utc))->getTimestamp();
            $people[$o->buyer]['sums'][] = [(float) $o->total, $o->currency];
        }

        return $people;
    }

    /** @return array<string, list<string>> */
    private function groups(array $people): array
    {
        $groups = array_fill_keys(array_keys(self::GROUPS), []);
        $groups['refill'] = $this->refill();
        $groups['problem'] = Order::whereIn('status', ['refunded', 'fully refunded'])->whereNotNull('buyer')->whereBetween('placed_at', [now()->subDays(120), now()->subDays(7)])->distinct()->limit(5000)->pluck('buyer')->map(strval(...))->all();
        $now = now()->getTimestamp();
        foreach ($people as $buyer => $p) {
            $last = ($now - end($p['at'])) / self::DAY;
            $group = match (true) {
                self::leaving($p['at'], $last) => 'leaving', count($p['at']) >= 3 && $last <= 180 => 'best', count($p['at']) === 1 && $last <= 60 => 'new', $last > 180 && $last <= 730 => 'lost', default => null,
            };
            if ($group) {
                $groups[$group][] = (string) $buyer;
            }
        }

        return $groups;
    }

    /** Waits at least a month and twice the usual time between the orders of this one person. */
    private static function leaving(array $at, float $last): bool
    {
        if (count($at) < 3 || $last < 30 || $last > 180) {
            return false;
        }
        $gaps = array_map(fn ($a, $b) => ($b - $a) / self::DAY, array_slice($at, 0, -1), array_slice($at, 1));
        sort($gaps);

        return $last > 2 * max(7, $gaps[intdiv(count($gaps), 2)]);
    }

    /** A product counts when it was bought again at least 5 times. The time in the middle says when it may be used up. */
    private function refill(): array
    {
        $at = [];
        $utc = new \DateTimeZone('UTC');
        $lines = OrderItem::sold()->whereNotNull('orders.buyer')->whereNotNull('product_ref')->where('placed_at', '>=', now()->subYears(2))->orderBy('placed_at')->limit(self::NEWEST)->toBase()->select(['orders.buyer', 'orders.store_id', 'product_ref', 'placed_at'])->cursor();
        foreach ($lines as $l) {
            $at["{$l->store_id}:{$l->product_ref}"][$l->buyer][] = (new \DateTimeImmutable($l->placed_at, $utc))->getTimestamp();
        }
        $now = now()->getTimestamp();
        $due = [];
        foreach ($at as $buyers) {
            $gaps = [];
            foreach ($buyers as $times) {
                foreach (array_slice($times, 1) as $i => $t) {
                    if ($t - $times[$i] >= 5 * self::DAY) { // Two orders in one week are one purchase.
                        $gaps[] = $t - $times[$i];
                    }
                }
            }
            if (count($gaps) < 5) {
                continue;
            }
            sort($gaps);
            $usual = $gaps[intdiv(count($gaps), 2)];
            foreach ($buyers as $buyer => $times) {
                $since = $now - end($times);
                if ($since >= 0.9 * $usual && $since <= 1.5 * $usual) {
                    $due[$buyer] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($due));
    }

    /** How many bought a second time within 90 days. Only people whose 90 days are over count. */
    private function again(array $people): ?int
    {
        $limit = now()->subDays(90)->getTimestamp();
        $old = array_filter($people, fn ($p) => $p['at'][0] <= $limit);

        return count($old) >= self::ENOUGH ? (int) round(100 * count(array_filter($old, fn ($p) => self::within($p, 90))) / count($old)) : null;
    }

    private static function within(array $p, int $days): bool
    {
        return isset($p['at'][1]) && $p['at'][1] - $p['at'][0] <= $days * self::DAY;
    }

    /** What one customer spends in the 12 months from the first order, in the currency used most. */
    private function worth(array $people): ?array
    {
        $year = 365 * self::DAY;
        $full = array_filter($people, fn ($p) => $p['at'][0] <= now()->getTimestamp() - $year);
        $counts = array_count_values(array_map(fn ($p) => $p['sums'][0][1], $full));
        arsort($counts);
        $currency = array_key_first($counts);
        $full = array_filter($full, fn ($p) => $p['sums'][0][1] === $currency);
        if (count($full) < self::ENOUGH) {
            return null;
        }
        $sum = 0;
        foreach ($full as $p) {
            foreach ($p['at'] as $i => $t) {
                $sum += $t - $p['at'][0] <= $year && $p['sums'][$i][1] === $currency ? $p['sums'][$i][0] : 0;
            }
        }

        return ['amount' => round($sum / count($full), 2), 'currency' => $currency, 'customers' => count($full)];
    }

    /** By the month of the first order: how many came back within 30, 60 and 90 days. Null while that time is not over. */
    private function months(array $people): array
    {
        $months = [];
        foreach ($people as $p) {
            $months[gmdate('Y-m', $p['at'][0])][] = $p;
        }
        krsort($months);
        $rows = [];
        foreach (array_slice($months, 0, 9, true) as $month => $list) {
            $end = CarbonImmutable::parse("{$month}-01", 'UTC')->endOfMonth();
            $back = fn (int $days) => $end->addDays($days)->isPast() && count($list) >= 5 ? (int) round(100 * count(array_filter($list, fn ($p) => self::within($p, $days))) / count($list)) : null;
            $rows[] = ['month' => $month, 'customers' => count($list), 'd30' => $back(30), 'd60' => $back(60), 'd90' => $back(90)];
        }

        return $rows;
    }

    private function agreed(array $buyers): int
    {
        return array_sum(array_map(fn ($part) => Contact::whereIn('buyer', $part)->where('status', 'subscribed')->count(), array_chunk($buyers, 1000)));
    }
}
