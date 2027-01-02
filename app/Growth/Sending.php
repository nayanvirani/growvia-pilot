<?php

namespace App\Growth;

use App\Models\Order;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Orders sent late, that arrived late, or were cancelled, week by week. Only days the shops really reported count. */
class Sending
{
    private const WEEKS = 12;

    /** Words of the shops for orders that need nobody to send them any more, or not yet. */
    private const NOT_OPEN = [...Order::LOST, 'shipped', 'delivered', 'completed', 'complete', 'fulfilled', 'pickup_complete', 'pending', 'pending_availability', 'on-hold', 'payment processing', 'checkout-draft', 'unfulfillable', 'partially_refunded'];

    public function __construct(private TenantContext $context) {}

    /** @return array{weeks: list<array>, now: array, before: array, stores: list<array>, overdue: array, send_days: ?int, known: bool} */
    public function overview(): array
    {
        $end = CarbonImmutable::now();
        $starts = array_map(fn ($i) => $end->subWeeks($i + 1), range(0, self::WEEKS - 1));
        $bar = 'CASE'.implode('', array_map(fn ($i) => " WHEN placed_at >= ? THEN {$i}", array_keys($starts))).' END';
        $late = $this->late('sent_at');
        $cancelled = $this->cancelled();
        $flags = Order::where('placed_at', '>=', end($starts))->where('placed_at', '<=', $end)->select(['tenant_id', 'store_id'])->selectRaw("{$bar} as bar", $starts)->selectRaw("CASE WHEN {$cancelled} THEN 1 ELSE 0 END as cancelled")
            ->selectRaw("CASE WHEN {$cancelled} THEN NULL WHEN sent_at IS NOT NULL AND {$late['known']} THEN CASE WHEN {$late['late']} THEN 1 ELSE 0 END END as late")
            ->selectRaw("CASE WHEN {$cancelled} THEN NULL WHEN arrived_at IS NOT NULL AND arrive_by IS NOT NULL THEN CASE WHEN arrived_at > arrive_by THEN 1 ELSE 0 END END as slow")
            ->selectRaw('CASE WHEN sent_at IS NOT NULL THEN '.self::hours('placed_at', 'sent_at').' END as hours');
        $rows = Order::fromSub($flags, 'orders')->groupBy('store_id', 'bar')
            ->selectRaw('store_id, bar, COUNT(*) as orders, SUM(cancelled) as cancelled, COUNT(late) as sent, COALESCE(SUM(late), 0) as late, COUNT(slow) as arrived, COALESCE(SUM(slow), 0) as slow, COUNT(hours) as timed, COALESCE(SUM(hours), 0) as hours')->toBase()->get();
        $sum = function ($group) {
            $n = fn (string $key) => (int) $group->sum($key);
            $share = fn (int $part, int $all) => $all >= 5 ? round(100 * $part / $all, 1) : null; // With fewer, one order would change everything.

            return ['orders' => $n('orders'), 'cancelled' => $n('cancelled'), 'cancelled_share' => $share($n('cancelled'), $n('orders')), 'sent' => $n('sent'), 'late' => $n('late'), 'late_share' => $share($n('late'), $n('sent')), 'arrived' => $n('arrived'), 'slow' => $n('slow'), 'slow_share' => $share($n('slow'), $n('arrived')), 'days' => $n('timed') ? round($group->sum('hours') / $n('timed') / 24, 1) : null];
        };
        $names = Store::pluck('name', 'id');

        return [
            'weeks' => array_map(fn ($i) => ['from' => $starts[$i]->setTimezone($this->context->tenant()->timezone)->toDateString()] + $sum($rows->where('bar', $i)), array_reverse(array_keys($starts))),
            'now' => $sum($rows->where('bar', '<', 4)), 'before' => $sum($rows->whereBetween('bar', [4, 7])),
            'stores' => $rows->where('bar', '<', 4)->groupBy('store_id')->map(fn ($g, $id) => ['name' => $names[$id] ?? 'Shop'] + $sum($g))->sortByDesc('orders')->values()->all(),
            'overdue' => ['count' => $this->overdue()->count(), 'list' => $this->overdue()->with('store:id,name')->orderBy('placed_at')->limit(20)->get(['id', 'store_id', 'external_id', 'placed_at', 'send_by'])->map(fn ($o) => ['number' => self::number($o->external_id), 'store' => $o->store?->name, 'placed_at' => $o->placed_at, 'send_by' => $o->send_by ?? $o->placed_at->copy()->addDays((int) $this->context->tenant()->send_days)])],
            'send_days' => $this->context->tenant()->send_days, 'known' => $rows->sum('sent') + $rows->sum('arrived') > 0,
        ];
    }

    /** Paid orders that should have left already. Only for shops that tell when an order was sent. */
    public function overdue(): Builder
    {
        $late = $this->late();
        $tells = Order::whereNotNull('sent_at')->where('placed_at', '>=', now()->subDays(90))->distinct()->pluck('store_id');

        return Order::whereIn('store_id', $tells)->whereNull('sent_at')->whereNull('cancelled_at')->whereNotIn('status', self::NOT_OPEN)->where('placed_at', '>=', now()->subDays(60))->whereRaw($late['known'])->whereRaw($late['late']);
    }

    /** @return array{known: string, late: string} SQL without outside input. Without a day from the shop, the promise of the owner counts. */
    private function late(?string $at = null): array
    {
        $days = (int) $this->context->tenant()->send_days;
        $at ??= "'".now()->utc()->format('Y-m-d H:i:s')."'";
        $promise = self::hours('placed_at', $at).' > '.(24 * $days);

        return $days ? ['known' => '1 = 1', 'late' => "CASE WHEN send_by IS NOT NULL THEN CASE WHEN {$at} > send_by THEN 1 ELSE 0 END WHEN {$promise} THEN 1 ELSE 0 END = 1"] : ['known' => 'send_by IS NOT NULL', 'late' => "{$at} > send_by"];
    }

    private function cancelled(): string
    {
        return "(cancelled_at IS NOT NULL OR status IN ('cancelled', 'canceled'))";
    }

    private static function hours(string $from, string $to): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => "((julianday({$to}) - julianday({$from})) * 24)",
            'pgsql' => '(EXTRACT(EPOCH FROM (CAST('.$to." AS timestamp) - {$from})) / 3600)",
            default => "(TIMESTAMPDIFF(MINUTE, {$from}, {$to}) / 60)",
        };
    }

    /** Shopify names an order by a long address. */
    private static function number(string $id): string
    {
        return str_contains($id, '/') ? substr(strrchr($id, '/'), 1) : $id;
    }
}
