<?php

namespace App\Growth;

use App\Models\AdWeek;
use App\Models\CampaignMetric;
use App\Models\Competitor;
use Carbon\CarbonImmutable;

/** People who saw an ad often click less. Seen from whole weeks of the same campaign. No AI. */
class TiredAds
{
    /** Weeks needed before anything is said. */
    private const WEEKS = 3;

    /** With fewer views in a week the clicks are chance. */
    private const VIEWS = 500;

    private const KEEP = 26;

    /** @param list<array{source: string, campaign_name: string, figures: array}> $rows Right after they were read */
    public static function keep(array $rows, int $tenant): void
    {
        // The figures are the seven days until yesterday. On a Monday that is exactly the week before.
        $week = CarbonImmutable::yesterday()->startOfWeek()->toDateString();
        $new = [];
        foreach ($rows as $r) {
            if (($f = $r['figures'])['week_views'] ?? 0) {
                $mark = self::mark($r['source'], $r['campaign_name']);
                $old = $new[$mark] ?? ['views' => 0, 'clicks' => 0]; // Two campaigns can have one name.
                $new[$mark] = ['tenant_id' => $tenant, 'source' => $r['source'], 'name' => mb_substr($r['campaign_name'], 0, 250), 'mark' => $mark, 'week' => $week, 'views' => $old['views'] + $f['week_views'], 'clicks' => $old['clicks'] + ($f['week_clicks'] ?? 0), 'seen' => isset($f['seen']) ? min(9999, $f['seen']) : null];
            }
        }
        foreach (array_chunk(array_values($new), 200) as $part) {
            AdWeek::upsert($part, ['tenant_id', 'mark', 'week'], ['views', 'clicks', 'seen']);
        }
        AdWeek::where('week', '<', now()->subWeeks(self::KEEP)->toDateString())->delete();
    }

    private static function mark(string $source, string $name): string
    {
        return md5($source.'|'.$name);
    }

    /** Campaigns of the last 30 days that still run, the most tired first. @return list<array> */
    public static function all(): array
    {
        $ads = CampaignMetric::ads()->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0 && ($m->figures['on'] ?? true) !== false)->unique(fn ($m) => self::mark($m->source, $m->campaign_name));
        $running = CarbonImmutable::yesterday()->isSunday() ? null : CarbonImmutable::yesterday()->startOfWeek()->toDateString(); // This week is not whole yet.
        $weeks = AdWeek::where('week', '>=', now()->subWeeks(9)->toDateString())->when($running, fn ($q) => $q->where('week', '<', $running))->orderBy('week')->get()->groupBy('mark');
        $list = $ads->map(function ($m) use ($weeks) {
            $w = ($weeks[self::mark($m->source, $m->campaign_name)] ?? collect())->where('views', '>=', self::VIEWS)->map(fn ($x) => ['week' => $x->week->toDateString(), 'rate' => round(100 * $x->clicks / $x->views, 2), 'seen' => $x->seen])->values();
            $last = $w->last();
            $best = $w->count() >= self::WEEKS ? $w->slice(0, -1)->max('rate') : null;

            return ['name' => $m->campaign_name, 'source' => $m->source, 'from' => CampaignMetric::from($m->source), 'spend' => round($m->figures['spend']), 'currency' => $m->figures['currency'] ?? null, 'weeks' => $w->all(), 'now' => $last['rate'] ?? null, 'best' => $best, 'seen' => $last['seen'] ?? null,
                'state' => match (true) {
                    ! $best => 'unknown', $last['rate'] <= 0.7 * $best => 'tired', $last['rate'] <= 0.85 * $best => 'weaker', default => 'good'
                }];
        });
        $order = ['tired' => 0, 'weaker' => 1, 'good' => 2, 'unknown' => 3];

        return $list->sortBy([fn ($a, $b) => $order[$a['state']] <=> $order[$b['state']], fn ($a, $b) => $b['spend'] <=> $a['spend']])->take(50)->values()->all();
    }

    /** Public ad libraries: everybody can look there. We only give the address and read nothing. @return list<array> */
    public static function libraries(): array
    {
        return Competitor::orderBy('name')->get(['name', 'host'])->map(fn ($c) => ['name' => $c->name, 'meta' => 'https://www.facebook.com/ads/library/?'.http_build_query(['active_status' => 'active', 'ad_type' => 'all', 'country' => 'ALL', 'q' => $c->name]), 'google' => 'https://adstransparency.google.com/?'.http_build_query(['region' => 'anywhere', 'domain' => $c->host])])->all();
    }
}
