<?php

namespace App\Growth;

use App\Catalog\Prices;
use App\Guard\Rules;
use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\Task;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Moves ad money between campaigns on paper and shows what may happen. Real changes are asked for, one answer for all of them. No AI. */
class Budget
{
    /** Money moved in one step while looking for a better split, as a share of everything. */
    private const STEP = 0.02;

    /** A campaign keeps at least this share, so it can still learn and show what it can do. */
    private const KEEP = 0.5;

    /** Fewer results than this are chance, so the campaign gets no more money. */
    private const RESULTS = 3;

    public function __construct(private AdChanges $changes, private Rules $rules) {}

    /** Campaigns that spent money in the last 30 days, in one currency. @return Collection<int, array> */
    public function rows(string $currency): Collection
    {
        return CampaignMetric::ads()->filter(fn ($m) => ($m->figures['currency'] ?? '') === $currency && ($m->figures['spend'] ?? 0) > 0)->map(fn ($m) => [
            'id' => $m->id, 'name' => $m->campaign_name, 'source' => $m->source, 'from' => CampaignMetric::from($m->source), 'spend' => (float) $m->figures['spend'], 'sales' => (float) ($m->figures['sales'] ?? 0), 'results' => (float) ($m->figures['results'] ?? 0),
            'week_spend' => (float) ($m->figures['week_spend'] ?? 0), 'week_sales' => (float) ($m->figures['week_sales'] ?? 0), 'budget' => $m->figures['budget'] ?? null, 'on' => $m->figures['on'] ?? null, 'ref' => (string) ($m->figures['ref'] ?? ''),
        ])->values();
    }

    /**
     * @param  array<int, float>|null  $wish  New amounts for 30 days by campaign. Null: the app suggests some.
     */
    public function show(Tenant $tenant, ?array $wish = null): array
    {
        $currency = Prices::rules($tenant)['currency'];
        $rows = $this->rows($currency)->reject(fn ($r) => $r['on'] === false);
        $counted = $rows->groupBy('source')->map(fn ($g) => $g->sum('sales') > 0);
        [$known, $other] = $rows->partition(fn ($r) => $counted[$r['source']]);
        $known = $known->sortByDesc('spend')->take(40)->values();
        $out = ['currency' => $currency, 'rows' => [], 'others' => $other->map(fn ($r) => ['name' => $r['name'], 'from' => $r['from'], 'spend' => round($r['spend'])])->values()->all(), 'up' => $this->rules->adLimit(), 'total' => null, 'stays' => ShopModel::basis($tenant)['stays'], 'suggested' => $wish === null];
        if ($known->isEmpty()) {
            return $out;
        }
        $new = $wish === null ? $this->better($known) : $known->mapWithKeys(fn ($r) => [$r['id'] => max(0, (float) ($wish[$r['id']] ?? $r['spend']))])->all();
        $sources = $this->changes->sources();
        $sum = ['now' => 0, 'new' => 0, 'sales' => 0, 'low' => 0, 'likely' => 0, 'high' => 0];
        foreach ($known as $r) {
            $to = $new[$r['id']];
            $sides = array_map(fn ($power) => self::sales($r, $to, $power), Scenarios::POWER);
            [$low, $high] = [min($sides), max($sides)];
            $return = $r['sales'] / $r['spend'];
            $week = $r['week_spend'] > 0.1 * $r['spend'] ? $r['week_sales'] / $r['week_spend'] : null;
            $up = $to / $r['spend'] - 1;
            $limit = 1 + $out['up'] / 100;
            $out['rows'][] = ['id' => $r['id'], 'name' => $r['name'], 'from' => $r['from'], 'now' => round($r['spend']), 'new' => round($to), 'sales' => round($r['sales']), 'return' => round($return, 2),
                'trend' => $week === null || $return <= 0 ? null : ($week < 0.7 * $return ? 'falling' : ($week > 1.3 * $return ? 'rising' : 'steady')), 'low' => round($low), 'likely' => round($sides['likely']), 'high' => round($high), 'few' => $r['results'] < self::RESULTS,
                'steps' => $up > 0 && $limit > 1 ? max(1, (int) ceil(round(log(1 + $up) / log($limit), 4))) : 1, 'self' => in_array($r['source'], $sources, true) && $r['budget'] !== null && $r['ref'] !== ''];
            foreach (['now' => $r['spend'], 'new' => $to, 'sales' => $r['sales'], 'low' => $low, 'likely' => $sides['likely'], 'high' => $high] as $k => $v) {
                $sum[$k] += $v;
            }
        }

        return ['total' => array_map(fn ($v) => round($v), $sum)] + $out;
    }

    private static function sales(array $r, float $to, float $power): float
    {
        return $to <= 0 ? 0 : $r['sales'] * ($to / $r['spend']) ** $power;
    }

    /** Takes small steps of money from where the last coin brings least to where it brings most. The sum stays the same. @return array<int, float> */
    private function better(Collection $rows): array
    {
        $power = Scenarios::POWER['likely'];
        $new = $rows->pluck('spend', 'id')->map(fn ($v) => (float) $v)->all();
        $step = self::STEP * array_sum($new);
        $most = 1 + max(0, $this->rules->adLimit()) / 100;
        $last = fn (array $r, float $at) => $at > 0 ? $power * $r['sales'] / $r['spend'] * ($at / $r['spend']) ** ($power - 1) : 0;
        for ($i = 0; $i < 60; $i++) {
            $give = $rows->filter(fn ($r) => self::KEEP * $r['spend'] <= $new[$r['id']] - $step)->sortBy(fn ($r) => $last($r, $new[$r['id']]))->first();
            $take = $rows->filter(fn ($r) => $r['results'] >= self::RESULTS && $most * $r['spend'] >= $new[$r['id']] + $step)->sortByDesc(fn ($r) => $last($r, $new[$r['id']]))->first();
            // A small difference is not worth a change.
            if (! $give || ! $take || $give['id'] === $take['id'] || $last($take, $new[$take['id']]) < 1.15 * $last($give, $new[$give['id']])) {
                break;
            }
            $new[$give['id']] -= $step;
            $new[$take['id']] += $step;
        }

        return $new;
    }

    /**
     * Asks for the new daily budgets. What the app cannot change itself becomes one task.
     *
     * @param  array<int, float>  $wish
     * @return array{asked: int, by_hand: int, left: list<string>}
     */
    public function ask(Tenant $tenant, array $wish, int $user): array
    {
        $shown = collect($this->show($tenant, $wish)['rows'])->keyBy('id');
        $bundle = Str::random(16);
        [$asked, $hand, $left] = [[], [], []];
        foreach ($this->rows(Prices::rules($tenant)['currency'])->whereIn('id', $shown->keys()) as $r) {
            $to = $shown[$r['id']]['new'];
            if (abs($to - $r['spend']) < 0.02 * $r['spend']) {
                continue;
            }
            if (! $shown[$r['id']]['self'] || $to <= 0) {
                $hand[] = "{$r['from']}, {$r['name']}: ".number_format($r['spend']).' to '.number_format($to).' in 30 days';

                continue;
            }
            // Never more than the limit at once. The rest comes with the next step.
            $factor = min($to / $r['spend'], 1 + $this->rules->adLimit() / 100);
            try {
                $asked[] = $this->changes->request($r['source'], $r['ref'], 'budget', floor(100 * $r['budget'] * $factor) / 100, $user, 'From sharing out the ad budget')->id;
            } catch (UserError $e) {
                $left[] = "{$r['name']}: {$e->getMessage()}";
            }
        }
        if (! $asked && ! $hand && ! $left) {
            throw new UserError('Nothing would change. Enter other amounts first.');
        }
        if (count($asked) > 1) {
            Approval::whereIn('id', $asked)->update(['bundle' => $bundle]);
        }
        if ($hand) {
            Task::create(['type' => 'ads', 'title' => 'Change '.(count($hand) === 1 ? 'an ad budget' : count($hand).' ad budgets').' by hand', 'details' => mb_substr(implode("\n", $hand), 0, 2000), 'link' => '/campaigns/budget']);
        }
        Audit::log('ads.shared', count($asked).' asked, '.count($hand).' by hand');

        return ['asked' => count($asked), 'by_hand' => count($hand), 'left' => $left];
    }
}
