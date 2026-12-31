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
        [$week, $before] = [$end->subDays(7), $end->subDays(14)];
        $pair = function (string $model, string $column = 'created_at') use ($week, $before) {
            $c = self::counts($model, ['current' => "{$column} >= ?", 'earlier' => "{$column} >= ? AND {$column} < ?"], [$week, $before, $week]);

            return [$c['current'], $c['earlier']];
        };
        $metrics = [
            'compare' => ['Texts written' => $pair(ContentItem::class), 'Texts published' => $pair(ContentItem::class, 'published_at'), 'New leads' => $pair(Lead::class), 'Orders' => $pair(Order::class, 'placed_at'), 'Automation runs' => $pair(WorkflowRun::class)],
            'revenue' => self::revenue(7),
            'pending' => Approval::where('status', 'pending')->count(),
            'open_tasks' => Task::where('status', 'open')->count(),
            'unusual' => array_column(Unusual::find(), 'text'),
            'weak_products' => Product::where('score', '<', 50)->count(),
        ];
        $request = $this->prompts->weekly($metrics);
        $summary = $simple ? ($request->template)() : $this->ai->run($request)->data;
        $report = Report::create(['period_start' => $week->toDateString(), 'period_end' => $end->toDateString(), 'metrics' => $metrics, 'summary' => $summary]);
        Audit::alert('Your weekly report is ready.', 'info', '/analytics');

        return $report;
    }
}
