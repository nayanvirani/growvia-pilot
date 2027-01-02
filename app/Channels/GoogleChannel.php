<?php

namespace App\Channels;

use App\Growth\AdStart;
use App\Models\ChannelAccount;
use App\Reports\Funnel;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

/** Analytics 4, Search Console and Google Ads. A campaign can be started, switched and given another daily budget. */
class GoogleChannel implements Channel, StartsAds
{
    use ApiCalls;

    private const ADS = 'https://www.googleapis.com/auth/adwords';

    private const SEARCH = 'https://www.googleapis.com/auth/webmasters.readonly';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        $scopes = ['openid', 'email', 'https://www.googleapis.com/auth/analytics.readonly'];
        $scopes = [...$scopes, ...(config('growvia.google.ads') ? [self::ADS] : []), ...(config('growvia.google.search') ? [self::SEARCH] : [])];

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

        // Somebody who connected before this was switched on, or left the box empty, has not allowed it.
        if (config('growvia.google.search') && $this->allowed($account, self::SEARCH)) {
            $sites = $this->call('Google Search Console', fn ($http) => $http->withToken($token)->get('https://www.googleapis.com/webmasters/v3/sites'))['siteEntry'] ?? [];
            $sites = array_filter($sites, fn ($s) => ($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser' && isset($s['siteUrl']));
            $options['search'] = array_values(array_map(fn ($s) => ['id' => $s['siteUrl'], 'name' => str_starts_with($s['siteUrl'], 'sc-domain:') ? substr($s['siteUrl'], 10).' (whole domain)' : $s['siteUrl']], $sites));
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
            $week = array_column(array_map(fn ($r) => ['id' => $r['campaign']['id'] ?? $r['campaign']['name'], 'm' => $r['metrics'] ?? []], $read('metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions_value', 'LAST_7_DAYS')), 'm', 'id');
            foreach ($read('customer.currency_code, '.self::STATE.', metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value, metrics.search_budget_lost_impression_share', 'LAST_30_DAYS') as $r) {
                $m = $r['metrics'] ?? [];
                $last = $week[$r['campaign']['id'] ?? $r['campaign']['name']] ?? [];
                $rows[] = ['source' => 'google_ads', 'campaign_name' => $r['campaign']['name'], 'figures' => ['ref' => (string) ($r['campaign']['id'] ?? ''), 'on' => ($r['campaign']['status'] ?? 'ENABLED') === 'ENABLED', 'budget' => self::budget($r), 'impressions' => (int) ($m['impressions'] ?? 0), 'clicks' => (int) ($m['clicks'] ?? 0), 'spend' => (int) ($m['costMicros'] ?? 0) / 1_000_000, 'conversions' => (float) ($m['conversions'] ?? 0), 'results' => (float) ($m['conversions'] ?? 0), 'sales' => (float) ($m['conversionsValue'] ?? 0),
                    'week_views' => (int) ($last['impressions'] ?? 0), 'week_clicks' => (int) ($last['clicks'] ?? 0), 'week_spend' => (int) ($last['costMicros'] ?? 0) / 1_000_000, 'week_sales' => (float) ($last['conversionsValue'] ?? 0), 'budget_lost' => (float) ($m['searchBudgetLostImpressionShare'] ?? 0), 'currency' => $r['customer']['currencyCode'] ?? null]];
            }
        }

        return $rows;
    }

    /** What people typed before they pressed an ad. Words the owner already added or shut out are left away. @return list<array> */
    public function adWords(ChannelAccount $account): array
    {
        $parts = $this->call('Google Ads', fn ($http) => $http->withToken($this->accessToken($account))->post($this->adsUrl("{$account->selected['ads']}/googleAds:searchStream"), [
            'query' => "SELECT campaign.name, customer.currency_code, search_term_view.search_term, metrics.clicks, metrics.cost_micros, metrics.conversions FROM search_term_view WHERE segments.date DURING LAST_30_DAYS AND metrics.clicks > 0 AND search_term_view.status = 'NONE' ORDER BY metrics.cost_micros DESC LIMIT 300",
        ]));

        return array_map(fn ($r) => [
            'campaign' => mb_substr($r['campaign']['name'] ?? '', 0, 250), 'word' => mb_substr($r['searchTermView']['searchTerm'] ?? '', 0, 250), 'clicks' => (int) ($r['metrics']['clicks'] ?? 0),
            'spend' => round((int) ($r['metrics']['costMicros'] ?? 0) / 1_000_000, 2), 'results' => round((float) ($r['metrics']['conversions'] ?? 0), 2), 'currency' => $r['customer']['currencyCode'] ?? null,
        ], array_merge(...array_map(fn ($b) => $b['results'] ?? [], array_values($parts))));
    }

    private function allowed(ChannelAccount $account, string $scope): bool
    {
        return $account->scopes === null || in_array($scope, $account->scopes, true);
    }

    /**
     * Search words and pages of 28 days, next to the 28 days before. Google needs about three days to finish a day.
     *
     * @return array{word: list<array>, page: list<array>}
     */
    public function searches(ChannelAccount $account): array
    {
        $site = $account->selected['search'];
        $token = $this->accessToken($account);
        $read = fn (string $by, int $from, int $to, int $most) => $this->call('Google Search Console', fn ($http) => $http->withToken($token)->post('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query', [
            'startDate' => now()->subDays($from)->toDateString(), 'endDate' => now()->subDays($to)->toDateString(), 'dimensions' => [$by], 'type' => 'web', 'rowLimit' => $most,
        ]))['rows'] ?? [];
        $both = function (string $by, int $most) use ($read) {
            $before = [];
            foreach ($read($by, 58, 31, $most) as $r) {
                $before[$r['keys'][0]] = $r;
            }

            return array_map(fn ($r) => ['name' => (string) $r['keys'][0], 'clicks' => (int) $r['clicks'], 'views' => (int) $r['impressions'], 'position' => (float) $r['position']]
                + (($b = $before[$r['keys'][0]] ?? null) ? ['clicks_before' => (int) $b['clicks'], 'position_before' => (float) $b['position']] : []), $read($by, 30, 3, $most));
        };

        return ['word' => $both('query', 1000), 'page' => $both('page', 500)];
    }

    public function mayChangeAds(ChannelAccount $account): bool
    {
        return (bool) config('growvia.google.ads') && $this->allowed($account, self::ADS);
    }

    public function readAd(ChannelAccount $account, string $campaign): array
    {
        $c = $this->campaign($account, $campaign);

        return ['on' => ($c['campaign']['status'] ?? '') === 'ENABLED', 'budget' => self::budget($c)];
    }

    public function changeAd(ChannelAccount $account, string $campaign, array $change): void
    {
        $customer = $account->selected['ads'];
        $send = fn (string $what, array $update, string $mask) => $this->call('Google Ads', fn ($http) => $http->withToken($this->accessToken($account))->post($this->adsUrl("{$customer}/{$what}:mutate"), ['operations' => [['update' => $update, 'updateMask' => $mask]]]));
        if (isset($change['on'])) {
            $send('campaigns', ['resourceName' => "{$customer}/campaigns/{$campaign}", 'status' => $change['on'] ? 'ENABLED' : 'PAUSED'], 'status');
        }
        if (isset($change['budget'])) {
            $c = $this->campaign($account, $campaign);
            if (self::budget($c) === null) {
                throw new ConnectorException('This budget is shared by several campaigns. Change it in Google Ads.', 'validation');
            }
            $send('campaignBudgets', ['resourceName' => $c['campaignBudget']['resourceName'], 'amountMicros' => (string) ((int) round($change['budget'] * 100) * 10_000)], 'amount_micros');
        }
    }

    private function ask(ChannelAccount $account, string $query): array
    {
        $parts = $this->call('Google Ads', fn ($http) => $http->withToken($this->accessToken($account))->post($this->adsUrl("{$account->selected['ads']}/googleAds:searchStream"), ['query' => $query]));

        return array_merge(...array_map(fn ($b) => $b['results'] ?? [], array_values($parts)));
    }

    public function adCurrency(ChannelAccount $account): ?string
    {
        return $this->ask($account, 'SELECT customer.currency_code FROM customer')[0]['customer']['currencyCode'] ?? null;
    }

    /** All parts go in one request: either the whole campaign exists afterwards, or nothing. */
    public function startAd(ChannelAccount $account, array $ad, string $key): string
    {
        $customer = $account->selected['ads'];
        // The name holds a part of the key, so an earlier try whose answer got lost is found again.
        $there = $this->ask($account, "SELECT campaign.id FROM campaign WHERE campaign.name = '".addcslashes($ad['name'], "'\\\\")."' AND campaign.status != 'REMOVED'");
        if ($there) {
            return (string) $there[0]['campaign']['id'];
        }
        [$budget, $campaign, $group] = ["{$customer}/campaignBudgets/-1", "{$customer}/campaigns/-2", "{$customer}/adGroups/-3"];
        $texts = fn (array $list) => array_map(fn ($t) => ['text' => $t], $list);
        $steps = [
            ['campaignBudgetOperation' => ['create' => ['resourceName' => $budget, 'name' => $ad['name'], 'deliveryMethod' => 'STANDARD', 'amountMicros' => (string) ((int) round($ad['budget'] * 100) * 10_000), 'explicitlyShared' => false]]],
            ['campaignOperation' => ['create' => ['resourceName' => $campaign, 'name' => $ad['name'], 'status' => 'ENABLED', 'advertisingChannelType' => 'SEARCH', 'campaignBudget' => $budget, 'targetSpend' => (object) [], 'endDateTime' => "{$ad['until']} 23:59:59", 'containsEuPoliticalAdvertising' => 'DOES_NOT_CONTAIN_EU_POLITICAL_ADVERTISING',
                'networkSettings' => ['targetGoogleSearch' => true, 'targetSearchNetwork' => false, 'targetContentNetwork' => false, 'targetPartnerSearchNetwork' => false], 'geoTargetTypeSetting' => ['positiveGeoTargetType' => 'PRESENCE', 'negativeGeoTargetType' => 'PRESENCE']]]],
            ['campaignCriterionOperation' => ['create' => ['campaign' => $campaign, 'location' => ['geoTargetConstant' => 'geoTargetConstants/'.(2000 + AdStart::COUNTRIES[$ad['country']][1])]]]],
            ['adGroupOperation' => ['create' => ['resourceName' => $group, 'campaign' => $campaign, 'name' => $ad['name'], 'status' => 'ENABLED', 'type' => 'SEARCH_STANDARD']]],
            ['adGroupAdOperation' => ['create' => ['adGroup' => $group, 'status' => 'ENABLED', 'ad' => ['responsiveSearchAd' => ['headlines' => $texts($ad['headlines']), 'descriptions' => $texts($ad['descriptions'])], 'finalUrls' => [$ad['link']]]]]],
            ...array_map(fn ($w) => ['adGroupCriterionOperation' => ['create' => ['adGroup' => $group, 'status' => 'ENABLED', 'keyword' => ['text' => $w, 'matchType' => 'PHRASE']]]], $ad['words']),
        ];
        $done = $this->call('Google Ads', fn ($http) => $http->withToken($this->accessToken($account))->post($this->adsUrl("{$customer}/googleAds:mutate"), ['mutateOperations' => $steps]));

        return last(explode('/', $done['mutateOperationResponses'][1]['campaignResult']['resourceName'] ?? throw new ConnectorException('Google did not say which campaign it made. Look there before you try again.', 'validation')));
    }

    private const NETWORKS = ['SEARCH' => 'Google search', 'SEARCH_PARTNERS' => 'Other search sites', 'CONTENT' => 'Other websites and apps', 'YOUTUBE' => 'YouTube', 'GMAIL' => 'Gmail', 'DISCOVER' => 'Google Discover', 'MAPS' => 'Google Maps', 'MIXED' => 'Several places together'];

    public function advice(ChannelAccount $account): array
    {
        $figures = fn (array $r) => ['clicks' => (int) ($r['metrics']['clicks'] ?? 0), 'spend' => round((int) ($r['metrics']['costMicros'] ?? 0) / 1_000_000, 2), 'results' => round((float) ($r['metrics']['conversions'] ?? 0), 2), 'sales' => round((float) ($r['metrics']['conversionsValue'] ?? 0), 2), 'currency' => $r['customer']['currencyCode'] ?? null];
        $metrics = 'customer.currency_code, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value';
        $places = $this->ask($account, "SELECT segments.ad_network_type, {$metrics} FROM campaign WHERE segments.date DURING LAST_30_DAYS AND metrics.cost_micros > 0");
        $sum = [];
        foreach ($places as $r) {
            $name = self::NETWORKS[$r['segments']['adNetworkType'] ?? ''] ?? 'Other places';
            $f = $figures($r);
            $sum[$name] = ['name' => $name, 'currency' => $f['currency']] + array_map(fn ($k) => $f[$k] + ($sum[$name][$k] ?? 0), ['clicks' => 'clicks', 'spend' => 'spend', 'results' => 'results', 'sales' => 'sales']);
        }
        // Only where the owner sets the bids. Everywhere else Google sets them.
        $bids = $this->ask($account, "SELECT campaign.name, campaign.bidding_strategy_type, ad_group_criterion.keyword.text, ad_group_criterion.effective_cpc_bid_micros, metrics.search_rank_lost_impression_share, {$metrics} FROM keyword_view WHERE segments.date DURING LAST_30_DAYS AND campaign.bidding_strategy_type = 'MANUAL_CPC' AND ad_group_criterion.status = 'ENABLED' AND metrics.clicks >= 10 ORDER BY metrics.cost_micros DESC LIMIT 200");

        return ['places' => array_values($sum), 'bids' => array_map(fn ($r) => ['word' => $r['adGroupCriterion']['keyword']['text'] ?? '', 'campaign' => $r['campaign']['name'] ?? '', 'bid' => round((int) ($r['adGroupCriterion']['effectiveCpcBidMicros'] ?? 0) / 1_000_000, 2), 'lost' => (float) ($r['metrics']['searchRankLostImpressionShare'] ?? 0)] + $figures($r), $bids)];
    }

    private function campaign(ChannelAccount $account, string $id): array
    {
        if (! preg_match('/^\d{1,20}$/D', $id)) {
            throw new ConnectorException('This campaign was not found.', 'validation');
        }
        $parts = $this->call('Google Ads', fn ($http) => $http->withToken($this->accessToken($account))->post($this->adsUrl("{$account->selected['ads']}/googleAds:searchStream"), ['query' => 'SELECT campaign.id, '.self::STATE." FROM campaign WHERE campaign.id = {$id}"]));

        return $parts[0]['results'][0] ?? throw new ConnectorException('This campaign is no longer in Google Ads.', 'validation');
    }

    private const STATE = 'campaign.status, campaign_budget.resource_name, campaign_budget.amount_micros, campaign_budget.explicitly_shared, campaign_budget.period';

    /** Only a daily budget that no other campaign uses. */
    private static function budget(array $row): ?float
    {
        $b = $row['campaignBudget'] ?? [];

        return empty($b['amountMicros']) || ($b['explicitlyShared'] ?? false) || ! in_array($b['period'] ?? 'DAILY', ['DAILY', 'UNSPECIFIED'], true) ? null : (int) $b['amountMicros'] / 1_000_000;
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

    /** How many people reached each step until they bought, in 30 days and in the 30 days before. */
    public function funnel(ChannelAccount $account): array
    {
        $json = $this->call('Google Analytics', fn ($http) => $http->withToken($this->accessToken($account))->post("https://analyticsdata.googleapis.com/v1beta/{$account->selected['analytics']}:runReport", [
            'dateRanges' => [['startDate' => '30daysAgo', 'endDate' => 'yesterday', 'name' => 'now'], ['startDate' => '60daysAgo', 'endDate' => '31daysAgo', 'name' => 'before']],
            'dimensions' => [['name' => 'eventName']], 'metrics' => [['name' => 'totalUsers']],
            'dimensionFilter' => ['filter' => ['fieldName' => 'eventName', 'inListFilter' => ['values' => array_keys(Funnel::STEPS)]]], 'limit' => 50,
        ]));
        $steps = ['now' => [], 'before' => []];
        foreach ($json['rows'] ?? [] as $r) {
            [$event, $when] = array_column($r['dimensionValues'], 'value') + [1 => 'now'];
            if (isset($steps[$when])) {
                $steps[$when][$event] = (int) $r['metricValues'][0]['value'];
            }
        }

        return $steps + ['read_at' => now()->toIso8601String()];
    }

    /** Where the buyers of 30 days came from, such as "google / cpc". */
    public function origins(ChannelAccount $account): array
    {
        $json = $this->call('Google Analytics', fn ($http) => $http->withToken($this->accessToken($account))->post("https://analyticsdata.googleapis.com/v1beta/{$account->selected['analytics']}:runReport", [
            'dateRanges' => [['startDate' => '30daysAgo', 'endDate' => 'today']], 'dimensions' => [['name' => 'sessionSourceMedium']],
            'metrics' => [['name' => 'ecommercePurchases'], ['name' => 'purchaseRevenue']], 'orderBys' => [['metric' => ['metricName' => 'purchaseRevenue'], 'desc' => true]], 'limit' => 100,
        ]));
        $rows = array_map(fn ($r) => ['from' => mb_substr($r['dimensionValues'][0]['value'], 0, 100), 'orders' => (int) $r['metricValues'][0]['value'], 'sales' => round((float) $r['metricValues'][1]['value'], 2)], $json['rows'] ?? []);

        return ['currency' => $json['metadata']['currencyCode'] ?? null, 'rows' => array_values(array_filter($rows, fn ($r) => $r['orders'] > 0 || $r['sales'] > 0)), 'read_at' => now()->toIso8601String()];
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
