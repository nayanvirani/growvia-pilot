<?php

namespace App\Reports;

use App\Models\CampaignMetric;
use App\Models\Lead;
use App\Models\MonthFigure;
use App\Models\Order;
use App\Models\Store;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\UserError;
use Carbon\CarbonImmutable;

/** The month before a customer started, next to the months since. A figure nobody knows stays unknown: it is never 0. */
class Progress
{
    /** In "hours", less is better. */
    public const FIGURES = ['visits', 'inquiries', 'leads', 'orders', 'sales', 'hours'];

    /** How many finished months can be chosen or shown. */
    private const MONTHS = 24;

    public function __construct(private Tenant $tenant) {}

    /** Finished months, the newest first. @return list<string> */
    public function finished(): array
    {
        $first = CarbonImmutable::now($this->tenant->timezone)->startOfMonth();

        return array_map(fn ($i) => $first->subMonths($i)->format('Y-m'), range(1, self::MONTHS));
    }

    public function overview(): array
    {
        $plan = $this->tenant->progress;
        $choices = $this->finished();
        $base = ['choices' => $choices, 'start' => $plan['start'] ?? null, 'currency' => $plan['currency'] ?? $this->currency(), 'targets' => (object) ($plan['targets'] ?? [])];
        if (! $plan) {
            return $base;
        }
        $months = array_values(array_unique([...array_filter($choices, fn ($m) => $m > $plan['start']), $plan['start']]));
        $rows = MonthFigure::whereIn('month', $months)->get()->keyBy('month');
        $live = $this->count($months, $plan['currency']);
        $list = array_map(function ($month) use ($rows, $live) {
            $typed = $rows[$month]->typed ?? [];
            $counted = array_replace($rows[$month]->counted ?? [], $live[$month]);

            return ['month' => $month, 'typed' => (object) $typed, 'counted' => (object) $counted, 'values' => array_replace($counted, $typed)];
        }, $months);
        $before = end($list)['values'];
        $compare = [];
        foreach (self::FIGURES as $key) {
            $latest = null;
            foreach ($list as $m) {
                if ($m['month'] !== $plan['start'] && isset($m['values'][$key])) {
                    $latest = ['month' => $m['month'], 'value' => $m['values'][$key]];
                    break;
                }
            }
            $old = $before[$key] ?? null;
            $target = $plan['targets'][$key] ?? null;
            $compare[] = [
                'key' => $key, 'before' => $old, 'latest' => $latest, 'target' => $target,
                'change' => $latest && $old > 0 ? (int) round(100 * ($latest['value'] - $old) / $old) : null,
                'reached' => $latest && $target !== null ? ($key === 'hours' ? $latest['value'] <= $target : $latest['value'] >= $target) : null,
            ];
        }
        $visits = CampaignMetric::where('source', 'google_analytics')->get(['figures'])->sum(fn ($m) => $m->figures['sessions'] ?? 0);

        return [...$base, 'compare' => $compare, 'months' => array_map(fn ($m) => [...$m, 'values' => (object) $m['values']], $list), 'google_visits' => $visits ?: null];
    }

    public function plan(array $data): void
    {
        $this->allowed($data['start']);
        $old = $this->tenant->progress ?? [];
        $this->tenant->update(['progress' => [...$old, 'start' => $data['start'], 'currency' => $data['currency'], 'targets' => self::numbers($data['targets'] ?? [])]]);
        if (($old['currency'] ?? $data['currency']) !== $data['currency']) {
            // Sales in another currency would be compared as if they were the same money.
            foreach (MonthFigure::all() as $row) {
                $row->update(['typed' => array_diff_key($row->typed ?? [], ['sales' => 1]), 'counted' => array_diff_key($row->counted ?? [], ['sales' => 1])]);
            }
        }
        $this->keep($data['start']);
    }

    /** An empty field goes back to what the app counted. */
    public function type(string $month, array $figures): void
    {
        $this->allowed($month);
        if (! $this->tenant->progress) {
            throw new UserError('Choose the month to start from first.');
        }
        MonthFigure::updateOrCreate(['month' => $month], ['typed' => self::numbers($figures)]);
    }

    private static function numbers(array $values): array
    {
        return array_map(fn ($v) => $v + 0, array_filter($values, fn ($v) => $v !== null));
    }

    /** Once a month: keeps the counted figures of the last month and asks for the others. */
    public function monthly(): bool
    {
        $month = $this->finished()[0];
        $plan = $this->tenant->progress;
        if (! $plan || ($plan['asked'] ?? '') >= $month || $plan['start'] >= $month) {
            return false;
        }
        $this->tenant->update(['progress' => [...$plan, 'asked' => $month]]);
        $this->keep($month);
        Audit::alert('Last month is over. Add its figures to see what changed since you started.', 'info', '/analytics/progress');

        return true;
    }

    private function keep(string $month): void
    {
        $row = MonthFigure::firstOrNew(['month' => $month]);
        $row->counted = array_replace($row->counted ?? [], $this->count([$month], $this->tenant->progress['currency'])[$month]);
        $row->save();
    }

    private function allowed(string $month): void
    {
        if (! in_array($month, $this->finished(), true)) {
            throw new UserError('Choose a month of the last two years that is already over.');
        }
    }

    /** The currency most of the newest orders are in. */
    private function currency(): string
    {
        return Order::fromSub(Order::latest('placed_at')->limit(200)->select(['tenant_id', 'currency']), 'orders')->groupBy('currency')->orderByRaw('COUNT(*) DESC')->value('currency')
            ?? Store::where('status', 'connected')->whereNotNull('currency')->value('currency') ?? 'INR';
    }

    /** @param list<string> $months @return array<string, array<string, int|float>> Only figures that cover the whole month. */
    private function count(array $months, string $currency): array
    {
        $out = array_fill_keys($months, []);
        $range = [];
        foreach ($months as $m) {
            $from = CarbonImmutable::createFromFormat('!Y-m', $m, $this->tenant->timezone);
            $range[$m] = [$from->utc(), $from->addMonth()->utc()];
        }
        $earliest = min(array_column($range, 0));

        // Every shop with orders must cover the month, or a newly connected shop would look like growth.
        $shops = Order::join('stores', 'stores.id', '=', 'orders.store_id')->groupBy('stores.id', 'stores.last_synced_at')->selectRaw('MIN(placed_at) as first, stores.last_synced_at as synced')->toBase()->get();
        $since = $shops->max('first');
        $until = $shops->contains(fn ($s) => $s->synced === null) ? null : $shops->min('synced');
        $covered = $since && $until ? array_filter($range, fn ($r) => $r[0]->gte(CarbonImmutable::parse($since, 'UTC')) && $r[1]->lte(CarbonImmutable::parse($until, 'UTC'))) : [];
        if ($covered) {
            $row = $this->sums(Order::whereNotIn('status', Order::LOST)->where('placed_at', '>=', $earliest), 'placed_at', $covered, ['orders' => ['1', []], 'sales' => ['CASE WHEN currency = ? THEN total ELSE 0 END', [$currency]]]);
            foreach (array_keys($covered) as $i => $m) {
                $out[$m] += ['orders' => (int) $row["orders{$i}"], 'sales' => round((float) $row["sales{$i}"], 2)];
            }
        }
        // Before the workspace existed nobody saved leads here, so a 0 would be wrong.
        $own = array_filter($range, fn ($r) => $r[0]->gte($this->tenant->created_at));
        if ($own) {
            $row = $this->sums(Lead::where('created_at', '>=', $earliest), 'created_at', $own, ['leads' => ['1', []]]);
            foreach (array_keys($own) as $i => $m) {
                $out[$m]['leads'] = (int) $row["leads{$i}"];
            }
        }

        return $out;
    }

    /** One query for all months. @param array<string, array{string, array}> $what name => [SQL without outside input, bindings] */
    private function sums($query, string $column, array $ranges, array $what): array
    {
        $sql = $bindings = [];
        foreach (array_values($ranges) as $i => [$from, $to]) {
            foreach ($what as $name => [$value, $extra]) {
                $sql[] = "SUM(CASE WHEN {$column} >= ? AND {$column} < ? THEN {$value} ELSE 0 END) as {$name}{$i}";
                array_push($bindings, $from, $to, ...$extra);
            }
        }

        return (array) $query->selectRaw(implode(', ', $sql), $bindings)->toBase()->first();
    }
}
