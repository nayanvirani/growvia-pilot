<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

/** Read-only: Analytics 4 and Google Ads campaign figures. */
class GoogleChannel implements Channel
{
    use ApiCalls;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        $scopes = ['openid', 'email', 'https://www.googleapis.com/auth/analytics.readonly'];
        if (config('growvia.google.ads')) {
            $scopes[] = 'https://www.googleapis.com/auth/adwords';
        }

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id' => config('growvia.google.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => implode(' ', $scopes), 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $me = $this->call('Google', fn ($http) => $http->withToken($tokens['credentials']['access_token'])->get('https://openidconnect.googleapis.com/v1/userinfo'));

        return ['external_id' => $me['sub'], 'name' => $me['email'] ?? 'Google account'] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $token = $this->accessToken($account);
        $summaries = $this->call('Google Analytics', fn ($http) => $http->withToken($token)->get('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', ['pageSize' => 200]));
        $options = ['analytics' => []];
        foreach ($summaries['accountSummaries'] ?? [] as $a) {
            foreach ($a['propertySummaries'] ?? [] as $p) {
                $options['analytics'][] = ['id' => $p['property'], 'name' => $p['displayName'].' ('.($a['displayName'] ?? '').')'];
            }
        }
        if (config('growvia.google.ads')) {
            $customers = $this->call('Google Ads', fn ($http) => $http->withToken($token)->get($this->adsUrl('customers:listAccessibleCustomers')));
            $options['ads'] = array_map(fn ($r) => ['id' => $r, 'name' => 'Account '.str_replace('customers/', '', $r)], $customers['resourceNames'] ?? []);
        }

        return $options;
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        throw new ConnectorException('Nothing can be published through Google.', 'validation');
    }

    public function metrics(ChannelAccount $account): array
    {
        $token = $this->accessToken($account);
        $rows = [];
        if ($property = $account->selected['analytics'] ?? null) {
            $json = $this->call('Google Analytics', fn ($http) => $http->withToken($token)->post("https://analyticsdata.googleapis.com/v1beta/{$property}:runReport", [
                'dateRanges' => [['startDate' => '30daysAgo', 'endDate' => 'today']], 'dimensions' => [['name' => 'sessionManualCampaignName']],
                'metrics' => [['name' => 'sessions'], ['name' => 'keyEvents'], ['name' => 'purchaseRevenue']], 'limit' => 500,
            ]));
            foreach ($json['rows'] ?? [] as $r) {
                $name = $r['dimensionValues'][0]['value'];
                if ($name === '' || $name === '(not set)') {
                    continue; // Visits without a utm_campaign tag belong to no campaign.
                }
                [$sessions, $events, $revenue] = array_column($r['metricValues'], 'value');
                $rows[] = ['source' => 'google_analytics', 'campaign_name' => $name, 'figures' => ['sessions' => (int) $sessions, 'conversions' => (float) $events, 'revenue' => (float) $revenue, 'currency' => $json['metadata']['currencyCode'] ?? null]];
            }
        }
        if (($customer = $account->selected['ads'] ?? null) && config('growvia.google.ads')) {
            $read = fn (string $fields, string $period) => array_merge(...array_map(fn ($b) => $b['results'] ?? [], array_values($this->call('Google Ads', fn ($http) => $http->withToken($token)->post($this->adsUrl("{$customer}/googleAds:searchStream"), [
                'query' => "SELECT campaign.id, campaign.name, {$fields} FROM campaign WHERE segments.date DURING {$period}",
            ])))));
            $week = array_column(array_map(fn ($r) => ['id' => $r['campaign']['id'] ?? $r['campaign']['name'], 'm' => $r['metrics'] ?? []], $read('metrics.cost_micros, metrics.conversions_value', 'LAST_7_DAYS')), 'm', 'id');
            foreach ($read('customer.currency_code, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value, metrics.search_budget_lost_impression_share', 'LAST_30_DAYS') as $r) {
                $m = $r['metrics'] ?? [];
                $last = $week[$r['campaign']['id'] ?? $r['campaign']['name']] ?? [];
                $rows[] = ['source' => 'google_ads', 'campaign_name' => $r['campaign']['name'], 'figures' => ['impressions' => (int) ($m['impressions'] ?? 0), 'clicks' => (int) ($m['clicks'] ?? 0), 'spend' => (int) ($m['costMicros'] ?? 0) / 1_000_000, 'conversions' => (float) ($m['conversions'] ?? 0), 'results' => (float) ($m['conversions'] ?? 0), 'sales' => (float) ($m['conversionsValue'] ?? 0),
                    'week_spend' => (int) ($last['costMicros'] ?? 0) / 1_000_000, 'week_sales' => (float) ($last['conversionsValue'] ?? 0), 'budget_lost' => (float) ($m['searchBudgetLostImpressionShare'] ?? 0), 'currency' => $r['customer']['currencyCode'] ?? null]];
            }
        }

        return $rows;
    }

    /** How often each page of the shop was opened in 30 days. @return array<string, int> path => views */
    public function pages(ChannelAccount $account): array
    {
        $property = $account->selected['analytics'] ?? null;
        $json = $property ? $this->call('Google Analytics', fn ($http) => $http->withToken($this->accessToken($account))->post("https://analyticsdata.googleapis.com/v1beta/{$property}:runReport", [
            'dateRanges' => [['startDate' => '30daysAgo', 'endDate' => 'today']], 'dimensions' => [['name' => 'pagePath']], 'metrics' => [['name' => 'screenPageViews']],
            'orderBys' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]], 'limit' => 5000,
        ])) : [];
        $views = [];
        foreach ($json['rows'] ?? [] as $r) {
            $views[$r['dimensionValues'][0]['value']] = (int) $r['metricValues'][0]['value'];
        }

        return $views;
    }

    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn ($refresh) => $this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));
    }

    private function grant(array $params): array
    {
        return $this->tokens($this->call('Google', fn ($http) => $http->asForm()->post(self::TOKEN, $params + ['client_id' => config('growvia.google.client_id'), 'client_secret' => config('growvia.google.client_secret')])));
    }

    private function adsUrl(string $path): string
    {
        return 'https://googleads.googleapis.com/'.config('growvia.google.ads_version').'/'.$path;
    }
}
