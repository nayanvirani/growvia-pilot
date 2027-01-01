<?php

namespace App\Growth;

use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Reports\Sales;
use App\Reports\Unusual;
use Carbon\CarbonImmutable;

/** The first page: how the shop is doing, what is new today and how far the goals of the month are. Counted, no AI. */
class Growth
{
    public function __construct(private Planner $planner) {}

    public function overview(Tenant $tenant, int $days, ?int $shop = null): array
    {
        $sales = Sales::period($days, $tenant->timezone, $shop);
        $main = $sales['currencies'][0] ?? null;
        $visits = $days === 30 ? Figures::visits() : null;
        $ideas = $this->planner->candidates($tenant);

        return [
            'shops' => Store::whereIn('id', Order::distinct()->select('store_id'))->orderBy('name')->get(['id', 'name', 'platform']), 'shop' => $shop,
            'days' => $days, 'comparable' => $sales['comparable'], 'dates' => $sales['dates'], 'step' => $sales['step'], 'main' => $main, 'others' => array_slice($sales['currencies'], 1),
            'visits' => $visits, 'visits_known' => Figures::visits() !== null, 'ads' => $days === 30 ? Figures::ads() : null, 'ads_known' => Figures::ads() !== null,
            'leads' => ['new' => Lead::where('created_at', '>=', now()->subDays($days))->count(), 'good' => Lead::where('created_at', '>=', now()->subDays($days))->where('fit_score', '>=', 60)->count()],
            'briefing' => $this->briefing($tenant, $ideas), 'goals' => $this->goals($tenant), 'currency' => $main['currency'] ?? $tenant->goals['currency'] ?? 'INR',
        ];
    }

    /** What happened in 7 or 30 days, next to the same time before. @return list<array{label: string, text: string, link: ?array{0: string, 1: string}}> */
    public function look(Tenant $tenant, int $days): array
    {
        $sales = Sales::period($days, $tenant->timezone);
        $main = $sales['currencies'][0] ?? null;
        $n = fn (int $n, string $one, ?string $more = null) => number_format($n).' '.($n === 1 ? $one : ($more ?? "{$one}s"));
        $money = fn (float $v) => "{$main['currency']} ".number_format($v);
        $from = now()->subDays($days);
        $new = fn (string $model, string $at = 'created_at') => [$model::where($at, '>=', $from)->count(), $model::whereBetween($at, [now()->subDays(2 * $days), $from])->count()];
        $movers = $sales['comparable'] ? Figures::movers($days, 30) : [];
        $up = array_find($movers, fn ($m) => $m['pieces_change'] >= 3);
        $down = array_find($movers, fn ($m) => $m['pieces_change'] <= -3);
        [$leads, $leadsBefore] = $new(Lead::class);
        [$out, $outBefore] = $new(ContentItem::class, 'published_at');
        $decided = Approval::where('reviewed_at', '>=', $from)->whereIn('status', ['approved', 'waiting', 'executing', 'executed', 'failed', 'rejected'])->selectRaw("SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as no, COUNT(*) as n")->toBase()->first();
        $credits = (int) AiUsage::where('created_at', '>=', $from)->where('status', '!=', 'failed')->sum('credits');

        return array_values(array_filter([
            ['label' => 'Sales', 'text' => $main ? "{$money($main['total'])} from {$n($main['orders'], 'order')}".($sales['comparable'] ? ". Before: {$money($main['earlier'])} from {$n($main['earlier_orders'], 'order')}." : '. Too early to compare.') : 'No order in this time.', 'link' => ['Details', '/analytics']],
            $up ? ['label' => 'Sold more', 'text' => "“{$up['product']}”: {$n($up['pieces'], 'piece')}, {$up['pieces_before']} before.", 'link' => null] : null,
            $down ? ['label' => 'Sold less', 'text' => "“{$down['product']}”: {$n($down['pieces'], 'piece')}, {$down['pieces_before']} before.", 'link' => ['Why?', '/analytics']] : null,
            ['label' => 'New companies', 'text' => "{$leads}, and {$leadsBefore} before.", 'link' => ['Lead Finder', '/leads']],
            ['label' => 'Posts and texts that went out', 'text' => "{$out}, and {$outBefore} before.", 'link' => ['Studio', '/studio']],
            ['label' => 'Your decisions', 'text' => $decided->n ? 'You said yes to '.($decided->n - $decided->no)." and no to {$decided->no}." : 'Nothing was decided.', 'link' => ['History', '/approvals?show=history']],
            ['label' => 'AI credits used', 'text' => number_format($credits), 'link' => null],
        ]));
    }

    /** @return list<array{label: string, text: string, link: ?array{0: string, 1: string}}> */
    private function briefing(Tenant $tenant, array $ideas): array
    {
        $unusual = Unusual::last($tenant);
        $bad = array_find($unusual, fn ($u) => ! $u['good']);
        $mover = Figures::comparable(7) ? (Figures::movers(7, 1)[0] ?? null) : null;
        $changed = match (true) {
            $mover && abs($mover['pieces_change']) >= 3 => "“{$mover['product']}”: {$mover['pieces']} pieces sold in 7 days, {$mover['pieces_before']} in the 7 days before.",
            $mover !== null => 'Your products sold about the same as the week before.',
            default => 'There are not enough orders yet to compare two weeks.',
        };
        $chance = array_find($ideas, fn ($i) => $i['kind'] === 'agent');
        $risk = array_find($ideas, fn ($i) => in_array($i['key'], ['connection', 'restock', 'ad'], true));
        $since = CarbonImmutable::now($tenant->timezone)->subDay()->startOfDay()->utc();
        $wrote = ContentItem::whereNotNull('agent_run_id')->where('created_at', '>=', $since)->groupBy('type')->selectRaw('type, COUNT(*) as n')->toBase()->pluck('n', 'type');
        $parts = array_filter(['listing' => $wrote['listing'] ?? 0, 'message' => $wrote['outreach'] ?? 0, 'post or text' => $wrote->except(['listing', 'outreach'])->sum()]);
        $credits = (int) AiUsage::whereNotNull('agent_run_id')->where('created_at', '>=', $since)->where('status', '!=', 'failed')->sum('credits');

        return [
            ['label' => 'What changed', 'text' => $changed, 'link' => ['Details', '/analytics']],
            ['label' => 'Best chance', 'text' => $chance ? "{$chance['title']}. {$chance['why']}" : 'Nothing stands out right now.', 'link' => $chance ? ['See the plan', '/week'] : null],
            ['label' => 'Risk', 'text' => $bad ? $bad['text'] : ($risk ? "{$risk['title']}. {$risk['why']}" : 'No risk found in your figures.'), 'link' => $bad ? ['Look at it', $bad['link']] : ($risk ? ['Look at it', $risk['link']] : null)],
            ['label' => 'Done by your agent', 'text' => ($parts ? 'Wrote '.implode(', ', array_map(fn ($n, $what) => "{$n} ".($n === 1 ? $what : ($what === 'post or text' ? 'posts and texts' : "{$what}s")), $parts, array_keys($parts))).' since yesterday.' : 'Nothing new since yesterday.').($credits ? " Used {$credits} AI ".($credits === 1 ? 'credit.' : 'credits.') : ''), 'link' => ['AI team', '/agent/team']],
        ];
    }

    /** Goals for the running month with what is reached. */
    public function goals(Tenant $tenant): array
    {
        $goals = $tenant->goals ?? [];
        $start = CarbonImmutable::now($tenant->timezone)->startOfMonth()->utc();

        return array_values(array_filter([
            isset($goals['sales']) ? ['key' => 'sales', 'label' => 'Sales', 'goal' => $goals['sales'], 'now' => round((float) Order::whereNotIn('status', Order::LOST)->where('currency', $goals['currency'])->where('placed_at', '>=', $start)->sum('total'), 2), 'currency' => $goals['currency']] : null,
            isset($goals['leads']) ? ['key' => 'leads', 'label' => 'Companies that fit well', 'goal' => $goals['leads'], 'now' => Lead::where('created_at', '>=', $start)->where('fit_score', '>=', 60)->count()] : null,
            isset($goals['listings']) ? ['key' => 'listings', 'label' => 'Listings with 80 or more', 'goal' => $goals['listings'], 'now' => Product::where('score', '>=', 80)->count()] : null,
        ]));
    }
}
