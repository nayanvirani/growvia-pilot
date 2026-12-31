<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

class MetaChannel implements Channel
{
    use ApiCalls;

    public function authorizeUrl(string $state, string $redirect): string
    {
        return 'https://www.facebook.com/'.config('growvia.meta.version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('growvia.meta.client_id'), 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'scope' => 'pages_show_list,pages_manage_posts,pages_read_engagement,ads_read',
            'auth_type' => 'rerequest', // Without this, Facebook does not ask again for a permission that was declined.
        ]);
    }

    public function connect(string $code, string $redirect): array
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
        $currency = collect($account->options['ads'] ?? [])->firstWhere('id', $id)['currency'] ?? null;
        $rows = $this->get($this->accessToken($account), "/{$id}/insights", ['level' => 'campaign', 'fields' => 'campaign_name,impressions,clicks,spend', 'date_preset' => 'last_30d', 'limit' => 200])['data'] ?? [];

        return array_map(fn ($r) => ['source' => 'meta_ads', 'campaign_name' => $r['campaign_name'], 'figures' => ['impressions' => (int) $r['impressions'], 'clicks' => (int) ($r['clicks'] ?? 0), 'spend' => (float) ($r['spend'] ?? 0), 'currency' => $currency]], $rows);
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
