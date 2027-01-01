<?php

namespace App\Growth;

use App\Models\Order;

/** People who bought for the first time. Counted by their code, never by name. */
class NewCustomers
{
    /** Days of orders needed before the month. With fewer, an old customer would look new. */
    private const HISTORY = 90;

    /** With fewer new customers the cost of one is mostly chance. */
    private const ENOUGH = 5;

    /** @return array{new: ?int, why: ?string} */
    public static function month(): array
    {
        $from = now()->subDays(Profit::DAYS);
        $known = Order::whereNotNull('buyer')->whereNotIn('status', Order::LOST);
        $first = (clone $known)->min('placed_at');
        if ($first === null) {
            return ['new' => null, 'why' => 'Your shop does not tell us which orders belong to the same buyer'];
        }
        if (now()->subDays(Profit::DAYS + self::HISTORY)->lt($first)) {
            return ['new' => null, 'why' => 'It needs four months of orders to know who is new'];
        }

        return ['new' => Order::fromSub((clone $known)->select('tenant_id', 'buyer')->groupBy('tenant_id', 'buyer')->havingRaw('MIN(placed_at) >= ?', [$from]), 'orders')->count(), 'why' => null];
    }

    /** All ad spending shared out among the new customers. Ads also reach old ones, so this is an upper value. */
    public static function cost(float $spend): array
    {
        $m = self::month();
        $enough = ($m['new'] ?? 0) >= self::ENOUGH;

        return $m + ['cost' => $enough && $spend > 0 ? round($spend / $m['new'], 2) : null] + ($m['new'] !== null && ! $enough ? ['few' => true] : []);
    }
}
