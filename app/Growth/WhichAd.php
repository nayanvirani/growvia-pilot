<?php

namespace App\Growth;

use App\Models\CampaignMetric;
use App\Models\ChannelAccount;

/** What each ad platform says it sold, next to what Google Analytics saw in the own shop. The truth is between both. */
class WhichAd
{
    /** @return array{connected: bool, read_at: ?string, rows: list<array>, currency: ?string, left: list<string>} */
    public static function show(): array
    {
        $seen = ChannelAccount::where('provider', 'google')->where('status', '!=', 'disconnected')->whereNotNull('origins')->orderByDesc('synced_at')->value('origins');
        $ads = CampaignMetric::ads()->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0);
        $currency = $seen['currency'] ?? $ads->countBy(fn ($m) => $m->figures['currency'] ?? '')->sortDesc()->keys()->first();
        $sums = [];
        foreach ($seen['rows'] ?? [] as $r) {
            if ($key = self::source($r['from'])) {
                $sums[$key] = ['sales' => ($sums[$key]['sales'] ?? 0) + $r['sales'], 'orders' => ($sums[$key]['orders'] ?? 0) + $r['orders']];
            }
        }
        $rows = [];
        foreach ($ads->filter(fn ($m) => ($m->figures['currency'] ?? '') === $currency)->groupBy('source') as $source => $g) {
            $outside = ! in_array($source, ['meta_ads', 'google_ads'], true); // These ads sell on the marketplace, not in the own shop.
            $says = round($g->sum(fn ($m) => $m->figures['sales'] ?? 0));
            $own = $outside || ! $seen ? null : round($sums[$source]['sales'] ?? 0);
            $rows[] = ['from' => CampaignMetric::from($source), 'spend' => round($g->sum(fn ($m) => $m->figures['spend'])), 'says' => $says, 'seen' => $own, 'orders' => $own === null ? null : (int) ($sums[$source]['orders'] ?? 0), 'gap' => $own === null ? null : $says - $own, 'outside' => $outside];
        }
        usort($rows, fn ($a, $b) => $b['spend'] <=> $a['spend']);

        return ['connected' => $seen !== null, 'read_at' => $seen['read_at'] ?? null, 'rows' => $rows, 'currency' => $currency ?: null, 'left' => $ads->map(fn ($m) => $m->figures['currency'] ?? '')->unique()->reject(fn ($c) => $c === $currency || $c === '')->values()->all()];
    }

    /** "google / cpc" is an ad, "google / organic" is not. */
    private static function source(string $from): ?string
    {
        [$where, $how] = array_map(trim(...), explode('/', mb_strtolower($from), 2)) + [1 => ''];
        if (! preg_match('/^(cpc|ppc|paid|paid[ _-]?social|paidsearch|cpm|display|ads?)$/', $how)) {
            return null;
        }

        return match (true) {
            str_contains($where, 'google') || $where === 'youtube' => 'google_ads', (bool) preg_match('/facebook|instagram|meta|^fb$|^ig$/', $where) => 'meta_ads', default => null,
        };
    }
}
