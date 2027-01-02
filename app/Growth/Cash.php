<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Models\CashEntry;
use App\Models\Document;
use App\Models\Order;
use App\Models\Store;
use App\Models\Tenant;
use App\Reports\Forecast;
use Carbon\CarbonImmutable;

/** Whether the money in the bank is enough for the next 30 days. Built from what the owner entered, unpaid invoices and the forecast. No AI. */
class Cash
{
    public const DAYS = 30;

    /** A fee that is this many points above the usual one of the shop is worth a look. */
    private const ABOVE = 3;

    /** @param ?array $forecast The result of Forecast::shop, when it is known already */
    public static function plan(Tenant $tenant, ?array $forecast = null): array
    {
        $o = $tenant->outlook ?? [];
        $rules = Prices::rules($tenant);
        $currency = $rules['currency'];
        $today = CarbonImmutable::today($tenant->timezone);
        $end = $today->addDays(self::DAYS);
        $lines = [];
        foreach (CashEntry::orderBy('day')->get() as $e) {
            $days = self::days($e, $today, $end);
            if ($days) {
                $lines[] = ['id' => $e->id, 'name' => $e->name, 'each' => $e->amount, 'low' => $e->amount * count($days), 'likely' => $e->amount * count($days), 'days' => $days, 'from' => 'you', 'every' => $e->every];
            }
        }
        foreach (Document::where('kind', 'invoice')->whereNull('paid_on')->where('currency', $currency)->whereNotNull('total')->whereNotNull('due_on')->where('due_on', '<=', $end->toDateString())->orderBy('due_on')->limit(100)->get() as $d) {
            $lines[] = ['id' => null, 'name' => 'Invoice: '.($d->supplier ?? $d->name), 'each' => -$d->total, 'low' => -$d->total, 'likely' => -$d->total, 'days' => [max($d->due_on->toDateString(), $today->toDateString())], 'from' => 'invoice', 'link' => "/documents/{$d->id}"];
        }
        $forecast ??= Forecast::shop($tenant);
        $why = match (true) {
            ! ($o['count_sales'] ?? true) => 'You chose not to count expected sales.', $forecast['why'] !== null => $forecast['why'], $forecast['currency'] !== $currency => "Your sales are in {$forecast['currency']}, this page counts in {$currency}.", default => null,
        };
        $net = (1 - $rules['fee_percent'] / 100) / self::DAYS;
        $each = $why ? null : ['low' => $forecast['low'] * $net, 'likely' => $forecast['likely'] * $net];
        $start = $today->addDays(1);
        if ($each) {
            // What is paid out now was sold some days ago. The speed is the same, so only the words say it.
            $lines[] = ['id' => null, 'name' => 'Sales that are paid out'.($rules['fee_percent'] ? ', after fees' : ''), 'each' => null, 'low' => $each['low'] * self::DAYS, 'likely' => $each['likely'] * self::DAYS, 'days' => null, 'from' => 'forecast'];
        }
        $ads = array_find(Figures::ads() ?? [], fn ($a) => $a['currency'] === $currency);
        if ($ads && $ads['spend'] > 0) {
            $lines[] = ['id' => null, 'name' => 'Ads, like in the last 30 days', 'each' => null, 'low' => -$ads['spend'], 'likely' => -$ads['spend'], 'days' => null, 'from' => 'ads'];
        }
        $out = ['currency' => $currency, 'balance' => $o['balance'] ?? null, 'balance_on' => $o['balance_on'] ?? null, 'least' => $o['cash_min'] ?? 0, 'count_sales' => $o['count_sales'] ?? true, 'no_sales' => $why,
            'from' => $today->toDateString(), 'to' => $end->toDateString(), 'lines' => array_map(fn ($l) => ['low' => round($l['low']), 'likely' => round($l['likely'])] + $l, $lines), 'lowest' => null, 'end' => null, 'points' => []];
        if ($out['balance'] === null) {
            return $out;
        }
        $now = ['low' => (float) $out['balance'], 'likely' => (float) $out['balance']];
        for ($day = $today; $day->lte($end); $day = $day->addDay()) {
            $at = $day->toDateString();
            foreach ($lines as $l) {
                foreach (['low', 'likely'] as $case) {
                    $now[$case] += $l['days'] === null ? ($day->gte($start) ? $l[$case] / self::DAYS : 0) : (in_array($at, $l['days'], true) ? $l['each'] : 0);
                }
            }
            $out['points'][] = ['day' => $at, 'low' => round($now['low']), 'likely' => round($now['likely'])];
        }
        // The careful case decides: it is worse to be surprised.
        $out['lowest'] = array_reduce($out['points'], fn ($a, $p) => $a === null || $p['low'] < $a['low'] ? $p : $a);
        $out['end'] = end($out['points']);

        return $out;
    }

    /** @return list<string> */
    private static function days(CashEntry $e, CarbonImmutable $today, CarbonImmutable $end): array
    {
        $first = CarbonImmutable::parse($e->day->toDateString(), $today->timezone);
        $days = [];
        for ($i = 0; $i < 600; $i++) {
            $day = match ($e->every) {
                'week' => $first->addWeeks($i), 'month' => $first->addMonthsNoOverflow($i), default => $first
            };
            if ($day->gt($end)) {
                break;
            }
            if ($day->gte($today)) {
                $days[] = $day->toDateString();
            }
            if ($e->every === 'once') {
                break;
            }
        }

        return $days;
    }

    /** Orders with a clearly higher fee than usual in the same shop. Only real fees from a report or the shop count. @return list<array> */
    public static function fees(): array
    {
        $found = [];
        foreach (Order::whereNotNull('fee')->where('total', '>', 0)->whereNotIn('status', Order::LOST)->where('placed_at', '>=', now()->subDays(60))->latest('placed_at')->limit(20_000)->toBase()->get(['store_id', 'external_id', 'total', 'fee', 'currency'])->groupBy('store_id') as $id => $orders) {
            if ($orders->count() < 20) {
                continue;
            }
            $percent = $orders->map(fn ($o) => 100 * $o->fee / $o->total);
            $usual = (float) $percent->median();
            $high = $orders->filter(fn ($o) => 100 * $o->fee / $o->total > $usual + self::ABOVE);
            // When many orders are above it, prices are simply mixed: a fixed fee weighs more on a small order.
            if ($high->isEmpty() || $high->count() > 0.15 * $orders->count()) {
                continue;
            }
            $found[] = ['shop' => Store::find($id)?->name ?? 'Shop', 'orders' => $high->count(), 'usual' => round($usual, 1), 'now' => round((float) $high->map(fn ($o) => 100 * $o->fee / $o->total)->median(), 1),
                'more' => round($high->sum(fn ($o) => $o->fee - $o->total * $usual / 100), 2), 'currency' => $orders[0]->currency, 'examples' => $high->take(3)->pluck('external_id')->values()->all()];
        }

        return $found;
    }
}
