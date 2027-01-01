<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

class MetaChannel implements ChangesAds, Channel
{
    use ApiCalls;

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://www.facebook.com/'.config('growvia.meta.version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('growvia.meta.client_id'), 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'scope' => 'pages_show_list,pages_manage_posts,pages_read_engagement,ads_read'.(config('growvia.meta.ads_write') ? ',ads_management' : ''),
            'auth_type' => 'rerequest', // Without this, Facebook does not ask again for a permission that was declined.
        ]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $app = ['client_id' => config('growvia.meta.client_id'), 'client_secret' => config('growvia.meta.client_secret')];
        $exchange = fn (array $params) => $this->call('Meta', fn ($http) => $http->get($this->url('/oauth/access_token'), $app + $params));
        $short = $exchange(['redirect_uri' => $redirect, 'code' => $code]);
        $tokens = $this->tokens($exchange(['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short['access_token'] ?? '']));
        $me = $this->get($tokens['credentials']['access_token'], '/me', ['fields' => 'id,name']);

        return ['external_id' => $me['id'], 'name' => $me['name'], 'scopes' => $this->allowed($tokens['credentials']['access_token'])] + $tokens;
    }

    /** Facebook lets people untick a permission. Not knowing must not stop the connection. */
    private function allowed(string $token): ?array
    {
        try {
            $rows = $this->get($token, '/me/permissions', [])['data'] ?? null;
        } catch (ConnectorException) {
            return null;
        }

        return is_array($rows) ? array_values(array_column(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'granted'), 'permission')) : null;
    }

    public function options(ChannelAccount $account): array
    {
        $token = $this->accessToken($account);

        return [
            'publish' => array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], $this->get($token, '/me/accounts', ['fields' => 'id,name', 'limit' => 100])['data'] ?? []),
            'ads' => array_map(fn ($a) => ['id' => $a['id'], 'name' => ($a['name'] ?? $a['id']).' ('.($a['currency'] ?? '').')', 'currency' => $a['currency'] ?? null], $this->get($token, '/me/adaccounts', ['fields' => 'id,name,currency', 'limit' => 100])['data'] ?? []),
        ];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        $pages = $this->get($this->accessToken($account), '/me/accounts', ['fields' => 'id,access_token', 'limit' => 100])['data'] ?? [];
        $token = collect($pages)->firstWhere('id', $post['target'])['access_token'] ?? throw new ConnectorException('This Facebook Page is no longer available to the connected account.', 'permission');
        $text = $post['body'] !== '' ? $post['body'] : $post['title'];
        $json = $this->call('Meta', fn ($http) => $post['image_url']
            ? $http->asForm()->post($this->url("/{$post['target']}/photos"), $this->auth($token) + ['url' => $post['image_url'], 'caption' => trim($text."\n\n".$post['link'])])
            : $http->asForm()->post($this->url("/{$post['target']}/feed"), $this->auth($token) + array_filter(['message' => $text, 'link' => $post['link']])));

        return 'https://www.facebook.com/'.($json['post_id'] ?? $json['id']);
    }

    public function metrics(ChannelAccount $account): array
    {
        $id = $account->selected['ads'] ?? null;
        if (! $id) {
            return [];
        }
        $currency = self::currency($account);
        $token = $this->accessToken($account);
        $read = fn (string $period) => $this->get($token, "/{$id}/insights", ['level' => 'campaign', 'fields' => 'campaign_id,campaign_name,impressions,clicks,spend,actions,action_values', 'date_preset' => $period, 'limit' => 200])['data'] ?? [];
        $week = array_column($read('last_7d'), null, 'campaign_id');
        // Switch and budget are only needed where they can be changed.
        $now = config('growvia.meta.ads_write') ? array_column($this->get($token, "/{$id}/campaigns", ['fields' => 'id,status,daily_budget', 'limit' => 200])['data'] ?? [], null, 'id') : [];

        return array_map(function ($r) use ($week, $currency, $now) {
            $last = $week[$r['campaign_id'] ?? ''] ?? [];

            $state = $now[$r['campaign_id'] ?? ''] ?? null;

            return ['source' => 'meta_ads', 'campaign_name' => $r['campaign_name'], 'figures' => ($state ? ['ref' => (string) $state['id']] + self::state($state, $currency) : []) + [
                'impressions' => (int) $r['impressions'], 'clicks' => (int) ($r['clicks'] ?? 0), 'spend' => (float) ($r['spend'] ?? 0), 'results' => self::purchases($r['actions'] ?? []), 'sales' => self::purchases($r['action_values'] ?? []),
                'week_spend' => (float) ($last['spend'] ?? 0), 'week_sales' => self::purchases($last['action_values'] ?? []), 'currency' => $currency,
            ]];
        }, $read('last_30d'));
    }

    /** Currencies without small coins in Meta's budgets. All others are written in hundredths. */
    private const WHOLE = ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'];

    /** A campaign without a budget of its own leaves it to its ad sets. */
    private static function state(array $c, ?string $currency): array
    {
        return ['on' => ($c['status'] ?? '') === 'ACTIVE', 'budget' => $currency && ! empty($c['daily_budget']) ? (int) $c['daily_budget'] / self::parts($currency) : null];
    }

    private static function parts(?string $currency): int
    {
        return in_array($currency, self::WHOLE, true) ? 1 : 100;
    }

    private static function currency(ChannelAccount $account): ?string
    {
        return collect($account->options['ads'] ?? [])->firstWhere('id', $account->selected['ads'] ?? null)['currency'] ?? null;
    }

    public function mayChangeAds(ChannelAccount $account): bool
    {
        return in_array('ads_management', $account->scopes ?? [], true);
    }

    public function readAd(ChannelAccount $account, string $campaign): array
    {
        return self::state($this->get($this->accessToken($account), '/'.self::number($campaign), ['fields' => 'id,status,daily_budget']), self::currency($account));
    }

    public function changeAd(ChannelAccount $account, string $campaign, array $change): void
    {
        $currency = self::currency($account) ?? throw new ConnectorException('Meta did not tell the currency of this account. Press Refresh the list first.', 'validation');
        $body = (isset($change['on']) ? ['status' => $change['on'] ? 'ACTIVE' : 'PAUSED'] : []) + (isset($change['budget']) ? ['daily_budget' => (int) round($change['budget'] * self::parts($currency))] : []);
        $this->call('Meta', fn ($http) => $http->asForm()->post($this->url('/'.self::number($campaign)), $this->auth($this->accessToken($account)) + $body));
    }

    private static function number(string $id): string
    {
        return preg_match('/^\d{1,25}$/D', $id) ? $id : throw new ConnectorException('This campaign was not found.', 'validation');
    }

    /** Meta lists the same purchase under several names. The first known one covers all places. */
    private static function purchases(array $actions): float
    {
        $by = array_column($actions, 'value', 'action_type');

        return (float) ($by['omni_purchase'] ?? $by['purchase'] ?? $by['offsite_conversion.fb_pixel_purchase'] ?? 0);
    }

    /** Meta tokens last about 60 days and cannot be renewed in the background. */
    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn () => throw new ConnectorException('Expired.', 'revoked'));
    }

    private function get(string $token, string $path, array $query): array
    {
        return $this->call('Meta', fn ($http) => $http->get($this->url($path), $this->auth($token) + $query));
    }

    private function auth(string $token): array
    {
        return ['access_token' => $token, 'appsecret_proof' => hash_hmac('sha256', $token, (string) config('growvia.meta.client_secret'))];
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.config('growvia.meta.version').$path;
    }
}
