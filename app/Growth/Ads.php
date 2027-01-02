<?php

namespace App\Growth;

use App\Agent\Agent;
use App\Guard\Rules;
use App\Models\AdWord;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Tenant;
use App\Platform\Features;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Collection;

/** The ads of every place side by side. It reads and warns. Changes go through AdChanges. */
class Ads
{
    private const ACCOUNTS = ['meta', 'google', 'amazonads'];

    /** Fewer clicks without a result are chance. */
    private const CLICKS = 10;

    /** Share of the month's spending from which a campaign is worth a warning. */
    private const WORTH = 0.05;

    public function __construct(private AdChanges $changes, private AdStart $start, private Rules $rules) {}

    public function overview(Tenant $tenant): array
    {
        $rows = $this->rows();
        $plan = $tenant->ads['budget'] ?? null;
        $sum = fn (Collection $g, string $key) => round($g->sum(fn ($r) => $r[$key] ?? 0), 2);
        $totals = $rows->groupBy('currency')->map(function ($g, $currency) use ($sum, $plan) {
            [$spend, $week] = [$sum($g, 'spend'), $sum($g, 'week_spend')];
            $counted = $g->where('counts', true);

            return [
                'currency' => $currency ?: null, 'spend' => $spend, 'week_spend' => $week, 'sales' => $counted->isEmpty() ? null : $sum($counted, 'sales'), 'results' => $counted->isEmpty() ? null : $sum($counted, 'results'),
                'return' => $this->per($sum($counted, 'sales'), $sum($counted, 'spend')), 'week_return' => $this->per($sum($counted, 'week_sales'), $sum($counted, 'week_spend')),
                'planned' => $plan && $plan['currency'] === $currency ? $plan['amount'] : null,
            ];
        })->sortByDesc('spend')->values()->all();

        return [
            'new_customers' => count($totals) === 1 ? NewCustomers::cost($totals[0]['spend']) + ['currency' => $totals[0]['currency']] : null,
            'connected' => ChannelAccount::whereIn('provider', self::ACCOUNTS)->get(['selected'])->contains(fn ($a) => ! empty($a->selected['ads'])), 'read_at' => ChannelAccount::whereIn('provider', self::ACCOUNTS)->whereNotNull('synced_at')->latest('synced_at')->value('synced_at'),
            'wasted' => $this->wasted($rows), 'found' => $this->found(), ...$this->hints(), 'can_start' => $this->start->sources(), 'started' => $this->start->started(), 'can_change' => $this->changes->sources(), 'ads_up' => Agent::rules($tenant)['limits']['ads_up'], 'totals' => $totals, 'plan' => $plan, 'warnings' => $this->warnings($tenant, $rows), 'campaigns' => $rows->sortByDesc('spend')->take(100)->values()->all(),
        ];
    }

    /** One row per campaign. "counts" says whether its account reports any sale at all. */
    private function rows(): Collection
    {
        $rows = CampaignMetric::ads()->toBase()
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->campaign_name, 'source' => $m->source, 'from_name' => CampaignMetric::from($m->source), 'currency' => $m->figures['currency'] ?? ''] + array_intersect_key($m->figures, array_flip(['spend', 'clicks', 'sales', 'results', 'week_spend', 'week_sales', 'budget_lost', 'ref', 'on', 'budget', 'from', 'to'])))
            ->filter(fn ($r) => ($r['spend'] ?? 0) > 0);
        $counts = $rows->groupBy('source')->map(fn ($g) => $g->contains(fn ($r) => ($r['sales'] ?? 0) > 0));

        return $rows->map(fn ($r) => $r + ['counts' => $counts[$r['source']], 'return' => $counts[$r['source']] ? $this->per($r['sales'] ?? 0, $r['spend']) : null])
            ->map(fn ($r) => $r + ['state' => match (true) {
                $r['return'] === null => 'unknown', $r['return'] < 1 => 'bad', $r['return'] < 2 => 'fair', default => 'good',
            }])->values();
    }

    /** Words that cost money again and again and brought nothing. Only where results are counted at all. @return list<array> */
    private function wasted(Collection $rows): array
    {
        if (! $rows->contains(fn ($r) => in_array($r['source'], ['google_ads', 'amazon_ads'], true) && ($r['results'] ?? 0) > 0)) {
            return [];
        }

        return AdWord::where('results', 0)->where('clicks', '>=', self::CLICKS)->orderByDesc('spend')->orderBy('id')->limit(20)->with('account:id,provider')->get(['channel_account_id', 'word', 'campaign', 'clicks', 'spend', 'currency'])
            ->map(fn ($w) => $w->only(['word', 'campaign', 'clicks', 'spend', 'currency']) + ['from' => $w->account->provider === 'google' ? 'Google' : 'Amazon'])->all();
    }

    /** Searches that already sold something and are no keyword of their own yet. @return list<array> */
    private function found(): array
    {
        return AdWord::where('results', '>=', 2)->orderByDesc('results')->orderBy('id')->limit(20)->with('account:id,provider')->get(['channel_account_id', 'word', 'campaign', 'clicks', 'spend', 'results', 'currency'])
            ->map(fn ($w) => $w->only(['word', 'campaign', 'clicks', 'spend', 'results', 'currency']) + ['from' => $w->account->provider === 'google' ? 'Google' : 'Amazon'])->all();
    }

    /** @return array{places: list<array>, bids: list<array>} */
    private function hints(): array
    {
        $places = $bids = [];
        foreach (ChannelAccount::whereIn('provider', ['meta', 'google'])->whereNotNull('advice')->get(['id', 'provider', 'advice', 'selected']) as $a) {
            if (empty($a->selected['ads'])) {
                continue;
            }
            $rows = collect($a->advice['places'] ?? [])->where('spend', '>', 0);
            [$spend, $sales] = [$rows->sum('spend'), $rows->sum('sales')];
            $usual = $this->per($sales, $spend);
            foreach ($rows->sortByDesc('spend')->take(12) as $r) {
                $return = $sales > 0 ? $this->per($r['sales'], $r['spend']) : null;
                $places[] = $r + ['from' => $a->provider === 'google' ? 'Google' : 'Meta', 'share' => round(100 * $r['spend'] / $spend), 'return' => $return, 'say' => match (true) {
                    $return === null || $r['spend'] < self::WORTH * $spend || $r['clicks'] < 2 * self::CLICKS => null, $return < 0.5 * $usual => 'weak', $return > 1.5 * $usual && $r['results'] >= 3 => 'strong', default => null,
                }];
            }
            $counted = $rows->sum('results') > 0;
            foreach ($counted ? $a->advice['bids'] ?? [] : [] as $b) {
                $return = $this->per($b['sales'], $b['spend']) ?? 0;
                $new = match (true) {
                    $b['bid'] <= 0 => null, $return < 1 && $b['clicks'] >= 2 * self::CLICKS => 0.8 * $b['bid'], $return >= 3 && $b['results'] >= 3 && $b['lost'] >= 0.3 => 1.1 * $b['bid'], default => null,
                };
                if ($new !== null) {
                    $bids[] = ['word' => $b['word'], 'campaign' => $b['campaign'], 'bid' => $b['bid'], 'better' => max(0.01, round($new, 2)), 'return' => $return, 'currency' => $b['currency']];
                }
            }
        }

        return ['places' => $places, 'bids' => array_slice($bids, 0, 20)];
    }

    private function per(float $sales, float $spend): ?float
    {
        return $spend > 0 ? round($sales / $spend, 2) : null;
    }

    /** @return list<array{key: string, level: string, title: string, text: string, steps: list<string>}> */
    private function warnings(Tenant $tenant, Collection $rows): array
    {
        $list = [];
        $add = function (string $level, string $key, string $title, string $text, array $steps, ?array $fix = null) use (&$list) {
            $list[] = compact('level', 'key', 'title', 'text', 'steps') + ['fix' => $fix];
        };
        $n = fn (float $v, string $currency) => trim($currency.' '.number_format($v));
        $all = $rows->groupBy('currency')->map->sum('spend');
        foreach ($rows->sortByDesc('spend') as $r) {
            $from = $r['from_name'];
            $name = '“'.mb_strimwidth($r['name'], 0, 80, '…').'”';
            if ($r['spend'] < self::WORTH * $all[$r['currency']]) {
                continue;
            }
            $ref = ($r['ref'] ?? '') !== '' ? ['source' => $r['source'], 'campaign' => $r['ref']] : null;
            if (($r['on'] ?? true) === false) {
                continue; // Somebody already switched it off.
            }
            if ($r['state'] === 'bad') {
                $fix = $ref && ($r['on'] ?? false) ? $ref + ['what' => 'off'] : null;
                $sold = (float) ($r['results'] ?? 0);
                $add('bad', "bad:{$r['source']}:{$r['name']}", "{$name} spent {$n($r['spend'], $r['currency'])} and brought {$n($r['sales'] ?? 0, $r['currency'])} in sales", "{$from}, ".$this->days($r).', '.number_format($sold).' '.($sold == 1 ? 'sale' : 'sales').'. It costs more than it brings.', $this->stop($r['source'], $r['name']), $fix);
            } elseif (($r['week_spend'] ?? 0) > 0.1 * $r['spend'] && $r['state'] === 'good' && $this->per($r['week_sales'] ?? 0, $r['week_spend']) < 0.5 * $r['return']) {
                $add('wait', "worse:{$r['source']}:{$r['name']}", "{$name} got weaker", "{$from}. It brought {$n($this->per($r['week_sales'] ?? 0, $r['week_spend']) * 100, $r['currency'])} for each 100 spent in the last 7 days, and ".number_format($r['return'] * 100).' over 30 days. Sales of the last days can still be counted later.', ['Look whether the product is in stock and the price is right.', 'If people have seen the ad often, show a new picture or text.', 'Wait a few days before you stop it.']);
            }
            if (($r['budget_lost'] ?? 0) >= 0.2 && $r['return'] >= 2) {
                $add('ok', "chance:{$r['source']}:{$r['name']}", "{$name} is often not shown because its daily budget is used up", "{$from}. It brings {$n($r['return'] * 100, $r['currency'])} for each 100 spent and missed about ".round(100 * $r['budget_lost']).'% of its chances.', ['Check under Profit that enough stays for you after the ad.', 'In Google Ads, open the campaign and press the budget. Raise it by about 20%.', 'Look again after one week.'], $ref && ($r['budget'] ?? null) && Agent::rules($tenant)['limits']['ads_up'] > 0 ? $ref + ['what' => 'budget', 'budget' => round($r['budget'] * (1 + min(20, Agent::rules($tenant)['limits']['ads_up']) / 100), 2)] : null);
            }
        }
        foreach ($rows->where('counts', false)->groupBy('source') as $source => $g) {
            $tool = ! in_array($source, ['meta_ads', 'google_ads'], true) ? ['Look whether the report has a column with the sales from ads, and choose it when you upload.', 'If nothing was sold, lower the budget and look at the product page first.'] : ($source === 'meta_ads' ? ['In Meta Events Manager, check that your shop sends the event “Purchase”.', 'Shopify and WooCommerce have a free Meta app that does this for you.'] : ['In Google Ads, open Goals and then Conversions. Add “Purchase” with its value.', 'Shopify and WooCommerce have a free Google app that does this for you.']);
            $add('wait', "blind:{$source}", CampaignMetric::from($source).' reports no sales from your ads', "{$n($g->sum('spend'), $g[0]['currency'])} were spent. Either nothing was sold, or sales are not counted.", $tool);
        }
        foreach (TiredAds::all() as $a) {
            if ($a['state'] === 'tired' && $a['spend'] >= self::WORTH * ($all[$a['currency'] ?? ''] ?? INF)) {
                $add('wait', "tired:{$a['source']}:{$a['name']}", '“'.mb_strimwidth($a['name'], 0, 80, '…').'” gets tired', "{$a['from']}. {$a['now']} of 100 views were clicked last week. In its best week it was {$a['best']}.", ['Show a new picture and start with another sentence.', 'Keep the old ad running next to it for a week.', 'Then pause the one that gets fewer clicks.']);
            }
        }
        $plan = $tenant->ads['budget'] ?? null;
        if ($plan && ($pace = $rows->where('currency', $plan['currency'])->sum('week_spend') * 30 / 7) > 1.15 * $plan['amount']) {
            $add('wait', 'pace', 'You spend faster than planned', 'At the speed of the last 7 days it will be '.$n($pace, $plan['currency']).' in 30 days. You planned '.$n($plan['amount'], $plan['currency']).'.', ['Lower the daily budget of the campaigns with the weakest return.', 'Or change your planned amount on this page.']);
        }
        $order = ['bad' => 0, 'wait' => 1, 'ok' => 2];
        usort($list, fn ($a, $b) => $order[$a['level']] <=> $order[$b['level']]);

        return array_slice($list, 0, 12);
    }

    private function days(array $row): string
    {
        return isset($row['from'], $row['to']) ? "{$row['from']} to {$row['to']}" : '30 days';
    }

    private function stop(string $source, string $name): array
    {
        if (! in_array($source, ['meta_ads', 'google_ads'], true)) {
            return ['Open the ads page of '.CampaignMetric::from($source).', for example “Campaign manager”.', "Find “{$name}” and pause it, or lower its daily budget by half.", 'Look at the product page before you start it again: price, pictures, stock and reviews.'];
        }

        return $source === 'meta_ads'
            ? ['Open Meta Ads Manager and choose Campaigns.', "Find “{$name}” and turn its switch off.", 'Or lower its daily budget by half and look again after a week.']
            : ['Open Google Ads and choose Campaigns.', "Press the green dot next to “{$name}” and choose Pause.", 'Or open its search terms and exclude words that do not fit.'];
    }

    /** Asks to stop a campaign that loses money. By the owner's rules it is done, asked or left alone. */
    private function propose(array $warnings): void
    {
        if (! config('growvia.agent.enabled') || $this->rules->may('ads') === 'never' || $this->rules->stopped()) {
            return;
        }
        $sources = $this->changes->sources();
        foreach ($warnings as $w) {
            if (($w['fix']['what'] ?? '') !== 'off' || ! in_array($w['fix']['source'], $sources, true) || $this->changes->open($w['fix']['source'], $w['fix']['campaign'])) {
                continue;
            }
            try {
                $this->changes->request($w['fix']['source'], $w['fix']['campaign'], 'off', reason: "{$w['title']}. {$w['text']}");
            } catch (UserError|ConnectorException) {
                // The warning is shown anyway, with the steps to do it by hand.
            }
        }
    }

    /** Tells about new problems once, after the figures were read. */
    public function watch(Tenant $tenant): void
    {
        if (! Features::on('ads', $tenant)) {
            return;
        }
        $told = array_filter($tenant->ads['told'] ?? [], fn ($at) => now()->subDays(14)->lt($at));
        $new = array_filter($this->warnings($tenant, $this->rows()), fn ($w) => $w['level'] !== 'ok' && ! isset($told[md5($w['key'])]));
        foreach ($new as $w) {
            $told[md5($w['key'])] = now()->toIso8601String();
        }
        $this->propose($new);
        if ($new) {
            $first = reset($new);
            Audit::alert("Ads: {$first['title']}".(count($new) > 1 ? ', and '.(count($new) - 1).' more.' : '.'), 'warning', '/campaigns/ads');
        }
        if ($told != ($tenant->ads['told'] ?? [])) {
            $tenant->update(['ads' => ['told' => $told] + ($tenant->ads ?? [])]);
        }
    }
}
