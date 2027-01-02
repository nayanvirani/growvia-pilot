<?php

namespace App\Billing;

use App\Models\CreditTopup;
use App\Models\Payment;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How the business is doing, worked out from the payments a super admin recorded. A payment for several
 * months counts with its monthly share. Currencies are never added together.
 */
class Business
{
    /** Every AI and picture request since a day, web search included and removed providers too. */
    public static function aiUsage(CarbonInterface $from): Builder
    {
        return DB::table('provider_usage')->join('service_providers', 'service_providers.id', '=', 'provider_usage.service_provider_id')->whereIn('kind', ['ai', 'image', 'video'])->where('day', '>=', $from->toDateString());
    }

    public function figures(int $months = 12): array
    {
        $payments = $this->payments();
        $first = $payments->groupBy('tenant_id')->map(fn ($p) => $p->min('cycle_start'));
        $topups = CreditTopup::acrossTenants()->whereNull('voided_at')->toBase()->get(['amount', 'currency', 'paid_on']);
        $from = CarbonImmutable::now()->startOfMonth()->subMonths($months - 1);
        $cost = self::aiUsage($from)->get(['day', 'cost']);

        $before = $this->paying($payments, $from->subDay()->toDateString());
        $rows = [];
        for ($i = 0; $i < $months; $i++) {
            $start = $from->addMonths($i);
            $end = $start->endOfMonth()->isFuture() ? CarbonImmutable::today() : $start->endOfMonth();
            $month = $start->format('Y-m');
            $now = $this->paying($payments, $end->toDateString());
            $lost = $before->keys()->diff($now->keys());
            $collected = fn ($list) => $list->filter(fn ($p) => str_starts_with($p->paid_on, $month))->groupBy('currency')->map(fn ($p) => round($p->sum('amount'), 2));
            $plans = $collected($payments);
            $extra = $collected($topups);
            $rows[] = [
                'month' => $month, 'running' => $end->isToday(), 'paying' => $now->count(),
                'mrr' => $now->groupBy('currency')->map(fn ($p) => round($p->sum('monthly'), 2)),
                'new' => $now->keys()->filter(fn ($id) => $first[$id] >= $start->toDateString())->count(),
                'returned' => $now->keys()->diff($before->keys())->filter(fn ($id) => $first[$id] < $start->toDateString())->count(),
                'lost' => $lost->count(), 'churn' => $before->count() ? round(100 * $lost->count() / $before->count(), 1) : null,
                'collected' => $plans->keys()->merge($extra->keys())->unique()->mapWithKeys(fn ($c) => [$c => round(($plans[$c] ?? 0) + ($extra[$c] ?? 0), 2)]),
                'ai_cost' => round($cost->filter(fn ($c) => str_starts_with($c->day, $month))->sum('cost'), 4),
            ];
            $before = $now;
        }
        $last = end($rows);
        $current = $this->paying($payments, CarbonImmutable::today()->toDateString());
        $perWorkspace = $current->groupBy('currency')->map(fn ($p) => round($p->sum('monthly') / $p->count(), 2));
        // Trials that ended in the last 90 days: how many of those workspaces have ever paid?
        $ended = Subscription::acrossTenants()->whereHas('tenant', fn ($q) => $q->whereNull('parent_id'))->whereBetween('trial_ends_at', [now()->subDays(90), now()])->pluck('tenant_id');
        $won = $ended->intersect($first->keys())->count();

        return [
            'months' => $rows, 'mrr' => $last['mrr'], 'paying' => $last['paying'], 'lost' => $last['lost'], 'churn' => $last['churn'],
            'per_workspace' => $perWorkspace,
            'costs' => DB::table('winning_costs')->where('month', '>=', $from->format('Y-m'))->orderByDesc('month')->orderBy('currency')->get(['month', 'currency', 'amount'])->each(fn ($c) => $c->amount = (float) $c->amount),
            'winning' => $this->winning($rows, $perWorkspace),
            'trials' => ['ended' => $ended->count(), 'paid' => $won, 'rate' => $ended->count() ? round(100 * $won / $ended->count(), 1) : null],
        ];
    }

    /** Each workspace with a paid cycle on this day and its monthly share. */
    public function incomeOn(string $day): Collection
    {
        return $this->paying($this->payments(), $day);
    }

    private function payments(): Collection
    {
        return Payment::acrossTenants()->whereNull('voided_at')->where('amount', '>', 0)->orderBy('id')->toBase()->get(['tenant_id', 'amount', 'currency', 'cycle_start', 'cycle_end', 'paid_on'])
            ->each(function ($p) {
                [$p->cycle_start, $p->cycle_end, $p->paid_on] = [substr($p->cycle_start, 0, 10), substr($p->cycle_end, 0, 10), substr($p->paid_on, 0, 10)];
                $p->monthly = (float) $p->amount / max(1 / 31, CarbonImmutable::parse($p->cycle_start)->diffInMonths(CarbonImmutable::parse($p->cycle_end)->addDay()));
            });
    }

    /** What a super admin spent on ads, fairs or sales people in a month. 0 removes the entry. */
    public function spent(string $month, string $currency, float $amount): void
    {
        $key = ['month' => $month, 'currency' => $currency];
        $amount > 0 ? DB::table('winning_costs')->updateOrInsert($key, ['amount' => $amount, 'updated_at' => now()]) : DB::table('winning_costs')->where($key)->delete();
    }

    /** Cost of one new customer over the last six months that have a cost, and how many months of payments bring it back. */
    private function winning(array $rows, Collection $perWorkspace): array
    {
        $new = array_column(array_slice($rows, -6), 'new', 'month');

        return DB::table('winning_costs')->whereIn('month', array_keys($new))->get()->groupBy('currency')->map(function ($costs, $currency) use ($new, $perWorkspace) {
            $customers = array_sum(array_intersect_key($new, array_flip($costs->pluck('month')->all())));
            $each = $customers ? round($costs->sum('amount') / $customers, 2) : null;
            $monthly = $perWorkspace[$currency] ?? 0;

            return ['currency' => $currency, 'spent' => round($costs->sum('amount'), 2), 'months' => $costs->count(), 'customers' => $customers, 'each' => $each, 'payback' => $each !== null && $monthly > 0 ? round($each / $monthly, 1) : null];
        })->values()->all();
    }

    /** Who has a paid cycle on this day, by workspace. When cycles overlap the last recorded payment counts, as in Billing. */
    private function paying(Collection $payments, string $day): Collection
    {
        return $payments->filter(fn ($p) => $p->cycle_start <= $day && $p->cycle_end >= $day)->keyBy('tenant_id');
    }
}
