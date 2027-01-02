<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

class PinterestChannel implements Channel, ShowsResults
{
    use ApiCalls;

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://www.pinterest.com/oauth/?'.http_build_query(['client_id' => config('growvia.pinterest.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => 'boards:read,pins:read,pins:write,user_accounts:read', 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $me = $this->call('Pinterest', fn ($http) => $http->withToken($tokens['credentials']['access_token'])->get($this->url('/user_account')));

        return ['external_id' => $me['id'] ?? $me['username'], 'name' => $me['username']] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $boards = [];
        $bookmark = null;
        do {
            $json = $this->call('Pinterest', fn ($http) => $http->withToken($this->accessToken($account))->get($this->url('/boards'), array_filter(['page_size' => 100, 'bookmark' => $bookmark])));
            array_push($boards, ...array_map(fn ($b) => ['id' => $b['id'], 'name' => $b['name']], $json['items'] ?? []));
            $bookmark = $json['bookmark'] ?? null;
        } while ($bookmark && count($boards) < 500);

        return ['publish' => $boards];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        if (! $post['image_url']) {
            throw new ConnectorException('A Pin needs an image.', 'validation');
        }
        $json = $this->call('Pinterest', fn ($http) => $http->withToken($this->accessToken($account))->post($this->url('/pins'), array_filter([
            'board_id' => $post['target'], 'title' => mb_substr($post['title'], 0, 100), 'description' => mb_substr($post['body'], 0, 800), 'link' => $post['link'],
            'media_source' => ['source_type' => 'image_url', 'url' => $post['image_url']],
        ])));

        return "https://www.pinterest.com/pin/{$json['id']}/";
    }

    /** Pinterest gives the figures of one Pin at a time, so only the newest are read. */
    public function figures(ChannelAccount $account, array $posts): array
    {
        $list = [];
        foreach (array_slice($posts, 0, 20) as $p) {
            if (! preg_match('#/pin/(\d+)/?$#D', $p['url'], $m)) {
                continue;
            }
            try {
                $all = $this->call('Pinterest', fn ($http) => $http->withToken($this->accessToken($account))->get($this->url("/pins/{$m[1]}/analytics"), ['start_date' => now()->utc()->subDays(89)->toDateString(), 'end_date' => now()->utc()->toDateString(), 'metric_types' => 'IMPRESSION,SAVE,TOTAL_COMMENTS,TOTAL_REACTIONS']))['all'] ?? [];
            } catch (ConnectorException $e) {
                if ($e->type !== 'validation') {
                    throw $e;
                }

                continue; // Deleted on Pinterest. The others still count.
            }
            $n = ($all['lifetime_metrics'] ?? []) + ($all['summary_metrics'] ?? []);
            $list[$p['url']] = ['likes' => (int) ($n['TOTAL_REACTIONS'] ?? 0), 'comments' => (int) ($n['TOTAL_COMMENTS'] ?? 0), 'shares' => (int) ($n['SAVE'] ?? 0), 'reach' => isset($n['IMPRESSION']) ? (int) $n['IMPRESSION'] : null];
        }

        return $list;
    }

    public function metrics(ChannelAccount $account): array
    {
        return [];
    }

    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn ($refresh) => $this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));
    }

    private function grant(array $params): array
    {
        return $this->tokens($this->call('Pinterest', fn ($http) => $http->withBasicAuth(config('growvia.pinterest.client_id'), config('growvia.pinterest.client_secret'))->asForm()->post($this->url('/oauth/token'), $params)));
    }

    private function url(string $path): string
    {
        return rtrim(config('growvia.pinterest.base_url'), '/').$path;
    }
}
