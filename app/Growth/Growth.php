<?php

namespace App\Growth;

use App\Models\AiUsage;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Reports\Sales;
use App\Reports\Unusual;
use Carbon\CarbonImmutable;

/** The first page: how the shop is doing, what is new today and how far the goals of the month are. Counted, no AI. */
class Growth
{
    public function __construct(private Planner $planner) {}

    public function overview(Tenant $tenant, int $days): array
    {
        $sales = Sales::period($days, $tenant->timezone);
        $main = $sales['currencies'][0] ?? null;
        $visits = $days === 30 ? Figures::visits() : null;
        $ideas = $this->planner->candidates($tenant);

        return [
            'days' => $days, 'comparable' => $sales['comparable'], 'dates' => $sales['dates'], 'step' => $sales['step'], 'main' => $main, 'others' => array_slice($sales['currencies'], 1),
            'visits' => $visits, 'visits_known' => Figures::visits() !== null, 'ads' => $days === 30 ? Figures::ads() : null, 'ads_known' => Figures::ads() !== null,
            'leads' => ['new' => Lead::where('created_at', '>=', now()->subDays($days))->count(), 'good' => Lead::where('created_at', '>=', now()->subDays($days))->where('fit_score', '>=', 60)->count()],
            'briefing' => $this->briefing($tenant, $ideas), 'goals' => $this->goals($tenant), 'currency' => $main['currency'] ?? $tenant->goals['currency'] ?? 'INR',
        ];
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
