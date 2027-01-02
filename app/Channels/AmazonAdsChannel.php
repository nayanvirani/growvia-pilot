<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\AmazonMarkets;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Sponsored ads at Amazon. It only reads. Amazon prepares each report for some minutes, so figures come in two visits. */
class AmazonAdsChannel implements Channel
{
    use ApiCalls;

    /** Region => [sign-in, tokens, figures] */
    private const REGIONS = [
        'eu' => ['https://eu.account.amazon.com/ap/oa', 'https://api.amazon.co.uk/auth/o2/token', 'https://advertising-api-eu.amazon.com'],
        'na' => ['https://www.amazon.com/ap/oa', 'https://api.amazon.com/auth/o2/token', 'https://advertising-api.amazon.com'],
        'fe' => ['https://apac.account.amazon.com/ap/oa', 'https://api.amazon.co.jp/auth/o2/token', 'https://advertising-api-fe.amazon.com'],
    ];

    private const MONEY = ['budgetCurrency.value', 'metric.clicks', 'metric.totalCost', 'metric.purchases'];

    private const REPORTS = [
        'month' => ['campaign.id', 'campaign.name', 'campaign.deliveryStatus', 'metric.impressions', 'metric.sales', ...self::MONEY],
        'week' => ['campaign.id', 'metric.impressions', 'metric.sales', ...self::MONEY],
        'words' => ['campaign.name', 'searchTerm.value', ...self::MONEY],
    ];

    private const LARGEST = 60_000_000;

    private string $country = 'IN';

    /** @var array<string, string> Report => address of the finished file */
    private array $files = [];

    public function in(?string $country): static
    {
        $this->country = AmazonMarkets::get($country)['code'];

        return $this;
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return $this->at($this->region())[0].'?'.http_build_query(['client_id' => config('growvia.amazonads.client_id'), 'scope' => 'advertising::campaign_management', 'response_type' => 'code', 'redirect_uri' => $redirect, 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant($this->region(), ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $tokens['credentials']['region'] = $this->region();
        $me = $this->call('Amazon', fn ($http) => $http->withToken($tokens['credentials']['access_token'])->get('https://api.amazon.com/user/profile'));
        if (empty($me['user_id'])) {
            throw new ConnectorException('Amazon did not say whose account this is. Start again.', 'validation');
        }

        return ['external_id' => mb_substr("{$this->region()}:{$me['user_id']}", 0, 190), 'name' => 'Amazon ads, '.AmazonMarkets::get($this->country)['name']] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $list = [];
        $next = null;
        do {
            $json = $this->api($account, '/adsAccounts/list', array_filter(['maxResults' => 100, 'nextToken' => $next]));
            foreach ($json['adsAccounts'] ?? [] as $a) {
                $list[] = ['id' => (string) $a['adsAccountId'], 'name' => mb_substr(($a['accountName'] ?? 'Ad account').(empty($a['countryCodes']) ? '' : ' ('.implode(', ', array_slice($a['countryCodes'], 0, 6)).')'), 0, 190)];
            }
            $next = $json['nextToken'] ?? null;
        } while ($next && count($list) < 500);

        return ['ads' => $list];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        throw new ConnectorException('Nothing can be published through Amazon ads.', 'validation');
    }

    /** Orders the reports on the first visit, and looks on the next ones whether all are finished. */
    public function ready(ChannelAccount $account): bool
    {
        $chosen = $account->selected['ads'] ?? null;
        $asked = $account->reports;
        if (! $chosen) {
            return true;
        }
        if (! $asked || $asked['account'] !== $chosen || now()->subHours(3)->gt($asked['at'])) {
            $this->order($account, $chosen);

            return false;
        }
        $done = [];
        foreach ($this->api($account, '/adsApi/v1/retrieve/reports', ['reportIds' => array_values($asked['ids'])])['success'] ?? [] as $r) {
            $report = $r['report'] ?? [];
            if (($report['status'] ?? '') === 'FAILED') {
                $account->update(['reports' => null]);
                throw new ConnectorException('Amazon could not prepare the ad report. The app asks again later.', 'validation');
            }
            if (($report['status'] ?? '') === 'COMPLETED') {
                $done[$report['reportId'] ?? ''] = $report['completedReportParts'][0]['url'] ?? '';
            }
        }
        $this->files = array_filter(array_map(fn ($id) => $done[$id] ?? null, $asked['ids']), fn ($url) => $url !== null);

        return count($this->files) === count($asked['ids']);
    }

    private function order(ChannelAccount $account, string $chosen): void
    {
        $day = fn (int $ago) => CarbonImmutable::now()->subDays($ago)->toDateString();
        $keys = array_keys(self::REPORTS);
        $json = $this->api($account, '/adsApi/v1/create/reports', [
            'accessRequestedAccounts' => [['advertiserAccountId' => $chosen]],
            'reports' => array_map(fn ($key) => ['format' => 'CSV', 'periods' => [['datePeriod' => ['startDate' => $day($key === 'week' ? 7 : 30), 'endDate' => $day(1)]]], 'query' => ['fields' => self::REPORTS[$key]]], $keys),
        ]);
        $ids = [];
        foreach ($json['success'] ?? [] as $r) {
            if (isset($keys[$r['index'] ?? -1], $r['report']['reportId'])) {
                $ids[$keys[$r['index']]] = $r['report']['reportId'];
            }
        }
        if (! isset($ids['month'], $ids['week'])) {
            throw new ConnectorException('Amazon did not accept the request for the ad report.', 'validation');
        }
        $account->update(['reports' => ['account' => $chosen, 'at' => now()->toIso8601String(), 'ids' => $ids]]);
    }

    public function metrics(ChannelAccount $account): array
    {
        if (! isset($this->files['month'], $this->files['week'])) {
            return [];
        }
        $week = array_column($this->rows('week'), null, 'campaign.id');
        $rows = [];
        foreach ($this->rows('month') as $r) {
            $w = $week[$r['campaign.id']] ?? [];
            $rows[] = ['source' => 'amazon_ads', 'campaign_name' => $r['campaign.name'] !== '' ? $r['campaign.name'] : $r['campaign.id'], 'figures' => [
                'spend' => round((float) $r['metric.totalCost'], 2), 'impressions' => (int) $r['metric.impressions'], 'clicks' => (int) $r['metric.clicks'], 'sales' => round((float) $r['metric.sales'], 2), 'results' => (float) $r['metric.purchases'],
                'week_views' => (int) ($w['metric.impressions'] ?? 0), 'week_clicks' => (int) ($w['metric.clicks'] ?? 0), 'week_spend' => round((float) ($w['metric.totalCost'] ?? 0), 2), 'week_sales' => round((float) ($w['metric.sales'] ?? 0), 2), 'on' => ! in_array(strtoupper($r['campaign.deliveryStatus']), ['PAUSED', 'ENDED', 'ARCHIVED', 'NOT_DELIVERING'], true), 'currency' => $r['budgetCurrency.value'] ?: null,
            ]];
        }

        return $rows;
    }

    /** What buyers typed before they pressed an ad. @return list<array> */
    public function adWords(): array
    {
        $rows = array_filter($this->rows('words'), fn ($r) => $r['searchTerm.value'] !== '' && (int) $r['metric.clicks'] > 0);
        usort($rows, fn ($a, $b) => (float) $b['metric.totalCost'] <=> (float) $a['metric.totalCost']);

        return array_map(fn ($r) => ['campaign' => mb_substr($r['campaign.name'], 0, 250), 'word' => mb_substr($r['searchTerm.value'], 0, 250), 'clicks' => (int) $r['metric.clicks'], 'spend' => round((float) $r['metric.totalCost'], 2), 'results' => round((float) $r['metric.purchases'], 2), 'currency' => $r['budgetCurrency.value'] ?: null], array_slice($rows, 0, 300));
    }

    /** @return list<array<string, string>> Rows by the names of our fields */
    private function rows(string $report): array
    {
        $url = $this->files[$report] ?? '';
        if ($url === '') {
            return []; // Finished, but without a single row.
        }
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! str_ends_with((string) parse_url($url, PHP_URL_HOST), '.amazonaws.com')) {
            throw new ConnectorException('Amazon named an unknown address for the ad report.', 'validation');
        }
        try {
            // The address itself is the key, so no sign-in goes with it.
            $answer = Http::timeout(90)->connectTimeout(8)->withoutRedirecting()->get($url);
        } catch (ConnectionException) {
            throw new ConnectorException('Amazon did not hand over the ad report.', 'retryable');
        }
        $text = $answer->successful() ? $answer->body() : throw new ConnectorException('Amazon did not hand over the ad report.', 'retryable');
        $text = str_starts_with($text, "\x1f\x8b") ? (string) @gzdecode($text, self::LARGEST) : $text;
        $file = fopen('php://temp', 'r+');
        fwrite($file, preg_replace('/^\xEF\xBB\xBF/', '', $text));
        rewind($file);
        $fields = self::REPORTS[$report];
        $head = array_map(fn ($h) => mb_strtolower(trim((string) $h)), fgetcsv($file, escape: '') ?: []);
        $at = array_combine($fields, array_map(fn ($f) => array_search(mb_strtolower($f), $head, true), $fields));
        if (in_array(false, $at, true)) {
            throw new ConnectorException('The ad report of Amazon has other columns than expected.', 'validation');
        }
        $rows = [];
        while (count($rows) < 20000 && ($cells = fgetcsv($file, escape: '')) !== false) {
            if (count($cells) === count($head)) {
                $rows[] = array_map(fn ($i) => trim((string) $cells[$i]), $at);
            }
        }
        fclose($file);

        return $rows;
    }

    private function region(): string
    {
        return AmazonMarkets::get($this->country)['region'];
    }

    /** @return array{string, string, string} */
    private function at(string $region): array
    {
        return self::REGIONS[$region] ?? self::REGIONS['eu'];
    }

    private function grant(string $region, array $params): array
    {
        return $this->tokens($this->call('Amazon', fn ($http) => $http->asForm()->post($this->at($region)[1], $params + ['client_id' => config('growvia.amazonads.client_id'), 'client_secret' => config('growvia.amazonads.client_secret')])));
    }

    private function api(ChannelAccount $account, string $path, array $data): array
    {
        $region = $account->credentials['region'] ?? 'eu';
        $token = $this->token($account, fn ($refresh) => $this->grant($region, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));

        return $this->call('Amazon', fn ($http) => $http->withToken($token)->withHeaders(['Amazon-Advertising-API-ClientId' => config('growvia.amazonads.client_id')])->post($this->at($region)[2].$path, $data ?: (object) []));
    }
}
