<?php

namespace App\Reports;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Report;
use App\Models\Task;
use App\Models\WorkflowRun;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

class Metrics
{
    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    /** Counts by condition in one query. @param array<string, string> $cases name => SQL condition without outside input */
    public static function counts(string $model, array $cases, array $bindings = []): array
    {
        $sql = implode(', ', array_map(fn ($n, $c) => "SUM(CASE WHEN {$c} THEN 1 ELSE 0 END) as {$n}", array_keys($cases), $cases));

        return array_map('intval', (array) $model::selectRaw($sql, $bindings)->toBase()->first());
    }

    /** Revenue stays split by currency: sums across currencies would mean nothing. */
    public static function revenue(int $days): array
    {
        return Order::where('placed_at', '>=', now()->subDays($days))->whereNotIn('status', Order::LOST)
            ->groupBy('currency')->selectRaw('currency, SUM(total) as total, COUNT(*) as orders')->toBase()->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'total' => (float) $r->total, 'orders' => (int) $r->orders])->all();
    }

    /** @param  bool  $simple  Without AI, for a customer who has no credits left or when no provider can answer */
    public function weekly(bool $simple = false): Report
    {
        $end = CarbonImmutable::now();

        return $this->write('week', [$end->subDays(14), $end->subDays(7), $end], self::revenue(7), $simple);
    }

    /** The calendar month that ended last, next to the one before. */
    public function monthly(bool $simple = false): Report
    {
        $tz = app(TenantContext::class)->tenant()->timezone;
        $end = CarbonImmutable::now($tz)->startOfMonth();
        $from = $end->subMonth();
        $sales = Sales::period(30, $tz, null, [$from->toDateString(), $end->subDay()->toDateString()]);

        return $this->write('month', [$from->subMonth(), $from, $end], array_map(fn ($c) => array_intersect_key($c, array_flip(['currency', 'total', 'orders', 'pieces', 'average'])), $sales['currencies']), $simple, [
            'refunds' => $sales['refunds'], 'best' => array_map(fn ($b) => ['title' => $b['title'], 'units' => $b['units']], array_slice($sales['best'], 0, 5)),
        ]);
    }

    /** @param array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable} $times Start of the time before, start and end */
    private function write(string $kind, array $times, array $revenue, bool $simple, array $more = []): Report
    {
        $month = $kind === 'month';
        [$before, $from, $end] = array_map(fn ($t) => $t->utc(), $times);
        $last = $month ? $end : $end->addMinute(); // What was made this second belongs to this week.
        $pair = function (string $model, string $column = 'created_at') use ($from, $before, $last) {
            $c = self::counts($model, ['current' => "{$column} >= ? AND {$column} < ?", 'earlier' => "{$column} >= ? AND {$column} < ?"], [$from, $last, $before, $from]);

            return [$c['current'], $c['earlier']];
        };
        $metrics = [
            'compare' => ['Texts written' => $pair(ContentItem::class), 'Texts published' => $pair(ContentItem::class, 'published_at'), 'New leads' => $pair(Lead::class), 'Orders' => $pair(Order::class, 'placed_at'), 'Automation runs' => $pair(WorkflowRun::class)],
            'revenue' => $revenue,
            'pending' => Approval::where('status', 'pending')->count(),
            'open_tasks' => Task::where('status', 'open')->count(),
            'unusual' => $month ? [] : array_column(Unusual::find(), 'text'),
            'weak_products' => Product::where('score', '<', 50)->count(),
        ] + $more;
        $request = $this->prompts->weekly($metrics, $month);
        $summary = $simple ? ($request->template)() : $this->ai->run($request)->data;
        [$first, $until] = $month ? [$times[1], $times[2]->subDay()] : [$from, $end];
        $report = Report::create(['kind' => $kind, 'period_start' => $first->toDateString(), 'period_end' => $until->toDateString(), 'metrics' => $metrics, 'summary' => $summary]);
        Audit::alert($month ? 'Your monthly report is ready.' : 'Your weekly report is ready.', 'info', '/analytics');

        return $report;
    }
}
