<?php

namespace App\Billing;

use App\Models\AiUsage;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * What each customer brings and costs in a month. Income is the monthly share of recorded payments. AI cost is
 * in dollars, so without an exchange rate from the super admin nothing is subtracted.
 */
class Costs
{
    private const WORK = [
        'Research and buyer search' => ['research', 'understand', 'search', 'outreach'],
        'Pictures' => ['picture', 'pictures', 'image'],
        'Films' => ['film'],
        'Questions and plans' => ['goal', 'question', 'campaigns', 'experiments', 'automation', 'weekly_report', 'briefing', 'week_plan'],
    ];

    public function __construct(private Business $business) {}

    public function figures(string $month): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $end = $start->endOfMonth();
        $rate = (float) config('growvia.billing.usd_rate');
        $income = $this->business->incomeOn(($end->isFuture() ? CarbonImmutable::today() : $end)->toDateString());
        $used = AiUsage::acrossTenants()->whereBetween('ai_usages.created_at', [$start, $end])->where('ai_usages.status', '!=', 'failed')
            ->join('tenants', 'tenants.id', '=', 'ai_usages.tenant_id')->groupByRaw('COALESCE(tenants.parent_id, tenants.id), ai_usages.task')
            ->selectRaw('COALESCE(tenants.parent_id, tenants.id) as root, ai_usages.task as task, SUM(ai_usages.cost) as cost')->toBase()->get();
        $cost = $used->groupBy('root')->map(fn ($u) => (float) $u->sum('cost'));

        $rows = Tenant::with('plan:id,name')->whereIn('id', $income->keys()->merge($cost->keys())->unique())->orderBy('name')->get(['id', 'name', 'plan_id'])->map(function ($t) use ($income, $cost, $rate) {
            $in = $income[$t->id] ?? null;
            $usd = round($cost[$t->id] ?? 0, 4);
            $inr = $in === null || $in->currency === 'INR';
            $spent = $rate > 0 ? round($usd * $rate, 2) : null;

            return ['id' => $t->id, 'name' => $t->name, 'plan' => $t->plan?->name, 'currency' => $in->currency ?? 'INR', 'income' => round($in->monthly ?? 0, 2), 'usd' => $usd, 'cost' => $spent, 'left' => $inr && $spent !== null ? round(($in->monthly ?? 0) - $spent, 2) : null];
        });
        $rupees = $rows->where('currency', 'INR');
        $sum = round($rupees->sum('income'), 2);
        $usd = round($cost->sum(), 4);
        $work = $used->groupBy(fn ($u) => array_find_key(self::WORK, fn ($tasks) => in_array($u->task, $tasks, true)) ?? 'Texts')->map(fn ($u) => round((float) $u->sum('cost'), 4))->sortDesc();

        return [
            'month' => $month, 'rate' => $rate, 'rows' => $rows->sortBy(fn ($r) => $r['left'] ?? INF)->values(),
            'income' => $sum, 'paying' => $income->count(), 'other_currencies' => $rows->where('currency', '!=', 'INR')->count(),
            'usd' => $usd, 'cost' => $rate > 0 ? round($usd * $rate, 2) : null, 'left' => $rate > 0 ? round($sum - $rupees->sum('cost'), 2) : null,
            'work' => $work->map(fn ($v, $k) => ['name' => $k, 'usd' => $v])->values(),
        ];
    }
}
