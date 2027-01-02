<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Pictures\Pictures;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Sleep;

class MetaChannel implements Channel, StartsAds, Talks
{
    use ApiCalls;

    private const INSTAGRAM = ['instagram_basic', 'instagram_content_publish', 'instagram_manage_insights'];

    private const INBOX = ['pages_read_user_content', 'pages_manage_engagement', 'pages_manage_metadata', 'pages_messaging'];

    /** @var array<string, string> Keys of the Pages, for this run only */
    private array $pages = [];

    /** @return list<string> */
    public static function scopes(): array
    {
        [$instagram, $inbox] = [config('growvia.meta.instagram'), config('growvia.meta.inbox')];

        return ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement', 'ads_read', ...(config('growvia.meta.ads_write') ? ['ads_management'] : []), ...($instagram ? self::INSTAGRAM : []),
            ...($inbox ? self::INBOX : []), ...($instagram && $inbox ? ['instagram_manage_comments', 'instagram_manage_messages'] : []), ...($instagram || $inbox ? ['read_insights'] : [])];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://www.facebook.com/'.config('growvia.meta.version').'/dialog/oauth?'.http_build_query([
            'client_id' => config('growvia.meta.client_id'), 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code', 'scope' => implode(',', self::scopes()),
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
        $instagram = config('growvia.meta.instagram') && in_array('instagram_basic', $account->scopes ?? [], true);
        $pages = $this->get($token, '/me/accounts', ['fields' => 'id,name'.($instagram ? ',instagram_business_account{id,username}' : ''), 'limit' => 100])['data'] ?? [];
        $linked = array_filter($pages, fn ($p) => isset($p['instagram_business_account']['id']));

        return [
            'publish' => [...array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], $pages), ...array_values(array_map(fn ($p) => ['id' => "ig:{$p['instagram_business_account']['id']}:{$p['id']}", 'name' => 'Instagram @'.($p['instagram_business_account']['username'] ?? $p['name'])], $linked))],
            'ads' => array_map(fn ($a) => ['id' => $a['id'], 'name' => ($a['name'] ?? $a['id']).' ('.($a['currency'] ?? '').')', 'currency' => $a['currency'] ?? null], $this->get($token, '/me/adaccounts', ['fields' => 'id,name,currency', 'limit' => 100])['data'] ?? []),
        ];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        [$id, $token] = $this->place($account, $post['target']);
        if (str_starts_with($post['target'], 'ig:')) {
            return $this->instagram($id, $token, $post);
        }
        $text = $post['body'] !== '' ? $post['body'] : $post['title'];
        $json = $this->call('Meta', fn ($http) => $post['image_url']
            ? $http->asForm()->post($this->url("/{$post['target']}/photos"), $this->auth($token) + ['url' => $post['image_url'], 'caption' => trim($text."\n\n".$post['link'])])
            : $http->asForm()->post($this->url("/{$post['target']}/feed"), $this->auth($token) + array_filter(['message' => $text, 'link' => $post['link']])));

        return 'https://www.facebook.com/'.($json['post_id'] ?? $json['id']);
    }

    /** Instagram first copies the picture and only then lets it be published. */
    private function instagram(string $id, string $token, array $post): string
    {
        $made = $this->post($token, "/{$id}/media", ['image_url' => $post['image_url'], 'caption' => $post['body'] !== '' ? $post['body'] : $post['title']] + (Pictures::isAi($post['image_url']) ? ['is_ai_generated' => 'true'] : []))['id'];
        for ($try = 1; $try <= 10; $try++) {
            $state = $this->get($token, "/{$made}", ['fields' => 'status_code'])['status_code'] ?? '';
            if ($state === 'FINISHED') {
                $ref = $this->post($token, "/{$id}/media_publish", ['creation_id' => $made])['id'];
                try {
                    return $this->get($token, "/{$ref}", ['fields' => 'permalink'])['permalink'] ?? 'https://www.instagram.com/';
                } catch (ConnectorException) {
                    return 'https://www.instagram.com/'; // It is online. Only its address is missing.
                }
            }
            if ($state !== 'IN_PROGRESS') {
                break;
            }
            Sleep::for(3)->seconds();
        }
        throw new ConnectorException('Instagram did not accept the picture. It must be a JPEG photo that is not extremely wide or tall.', 'validation');
    }

    /** @return array{string, string} Number of the Page or Instagram account, and the key of its Page */
    private function place(ChannelAccount $account, string $target): array
    {
        [$id, $page] = preg_match('/^ig:(\d+):(\d+)$/D', $target, $m) ? [$m[1], $m[2]] : [$target, $target];
        $this->pages = $this->pages ?: array_column($this->get($this->accessToken($account), '/me/accounts', ['fields' => 'id,access_token', 'limit' => 100])['data'] ?? [], 'access_token', 'id');

        return [$id, $this->pages[$page] ?? throw new ConnectorException('This Facebook Page is no longer available to the connected account.', 'permission')];
    }

    public function posts(ChannelAccount $account, string $target): array
    {
        [$id, $token] = $this->place($account, $target);
        if (str_starts_with($target, 'ig:')) {
            return array_map(fn ($p) => ['ref' => (string) $p['id'], 'url' => $p['permalink'] ?? null, 'target' => $target, 'text' => $p['caption'] ?? '', 'likes' => (int) ($p['like_count'] ?? 0), 'comments' => (int) ($p['comments_count'] ?? 0), 'shares' => 0, 'at' => $p['timestamp']],
                $this->get($token, "/{$id}/media", ['fields' => 'id,permalink,caption,timestamp,like_count,comments_count', 'limit' => 50])['data'] ?? []);
        }

        return array_map(fn ($p) => ['ref' => (string) $p['id'], 'url' => "https://www.facebook.com/{$p['id']}", 'target' => $target, 'text' => $p['message'] ?? '', 'likes' => (int) ($p['reactions']['summary']['total_count'] ?? 0), 'comments' => (int) ($p['comments']['summary']['total_count'] ?? 0), 'shares' => (int) ($p['shares']['count'] ?? 0), 'at' => $p['created_time']],
            $this->get($token, "/{$id}/published_posts", ['fields' => 'id,message,created_time,shares,reactions.limit(0).summary(total_count),comments.limit(0).summary(total_count)', 'limit' => 50])['data'] ?? []);
    }

    public function reach(ChannelAccount $account, string $target, string $ref): ?int
    {
        [, $token] = $this->place($account, $target);
        $row = $this->get($token, "/{$ref}/insights", ['metric' => str_starts_with($target, 'ig:') ? 'viewers' : 'post_total_media_view_unique'])['data'][0] ?? [];
        $value = $row['values'][0]['value'] ?? $row['total_value']['value'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public function comments(ChannelAccount $account, string $target, string $ref): array
    {
        [$id, $token] = $this->place($account, $target);
        if (str_starts_with($target, 'ig:')) {
            $own = mb_strtolower(ltrim(strstr((string) (collect($account->options['publish'] ?? [])->firstWhere('id', $target)['name'] ?? ''), '@') ?: '', '@'));
            $ours = fn (array $c) => $own !== '' && mb_strtolower($c['username'] ?? '') === $own;

            return array_values(array_map(fn ($c) => ['external_id' => (string) $c['id'], 'person' => null, 'text' => $c['text'] ?? '', 'at' => $c['timestamp'], 'url' => null, 'answered' => array_any($c['replies']['data'] ?? [], $ours)],
                array_filter($this->get($token, "/{$ref}/comments", ['fields' => 'id,text,timestamp,username,replies{username}', 'limit' => 50])['data'] ?? [], fn ($c) => ! $ours($c))));
        }
        $ours = fn (array $c) => ($c['from']['id'] ?? null) === $id;

        return array_values(array_map(fn ($c) => ['external_id' => (string) $c['id'], 'person' => null, 'text' => $c['message'] ?? '', 'at' => $c['created_time'], 'url' => $c['permalink_url'] ?? null, 'answered' => array_any($c['comments']['data'] ?? [], $ours)],
            array_filter($this->get($token, "/{$ref}/comments", ['fields' => 'id,message,created_time,permalink_url,from{id},comments{from{id}}', 'order' => 'reverse_chronological', 'limit' => 50])['data'] ?? [], fn ($c) => ! $ours($c))));
    }

    public function conversations(ChannelAccount $account, string $target): array
    {
        [$id, $token] = $this->place($account, $target);
        $instagram = str_starts_with($target, 'ig:');
        $page = $instagram ? explode(':', $target)[2] : $id;
        $list = [];
        foreach ($this->get($token, "/{$page}/conversations", ['platform' => $instagram ? 'instagram' : 'messenger', 'fields' => 'id,updated_time,messages.limit(10){id,created_time,from,message}', 'limit' => 25])['data'] ?? [] as $c) {
            $asked = [];
            foreach ($c['messages']['data'] ?? [] as $m) { // Newest first
                if (in_array($m['from']['id'] ?? null, [$id, $page], true)) {
                    break;
                }
                $asked[] = $m;
            }
            $newest = $asked[0] ?? $c['messages']['data'][0] ?? null;
            if ($newest) {
                $list[] = ['external_id' => (string) $c['id'], 'person' => $asked ? (string) $newest['from']['id'] : null, 'text' => implode("\n", array_reverse(array_filter(array_column($asked, 'message')))), 'at' => $newest['created_time'], 'url' => $instagram ? 'https://www.instagram.com/direct/inbox/' : 'https://business.facebook.com/latest/inbox', 'answered' => ! $asked];
            }
        }

        return $list;
    }

    public function reply(ChannelAccount $account, string $target, string $kind, string $to, string $text): void
    {
        [$id, $token] = $this->place($account, $target);
        $instagram = str_starts_with($target, 'ig:');
        if ($kind === 'message') {
            $this->post($token, '/'.($instagram ? explode(':', $target)[2] : $id).'/messages', ['recipient' => json_encode(['id' => $to]), 'messaging_type' => 'RESPONSE', 'message' => json_encode(['text' => $text])]);
        } else {
            $this->post($token, "/{$to}/".($instagram ? 'replies' : 'comments'), ['message' => $text]);
        }
    }

    public function metrics(ChannelAccount $account): array
    {
        $id = $account->selected['ads'] ?? null;
        if (! $id) {
            return [];
        }
        $currency = self::currency($account);
        $token = $this->accessToken($account);
        $read = fn (string $period) => $this->get($token, "/{$id}/insights", ['level' => 'campaign', 'fields' => 'campaign_id,campaign_name,impressions,clicks,frequency,spend,actions,action_values', 'date_preset' => $period, 'limit' => 200])['data'] ?? [];
        $week = array_column($read('last_7d'), null, 'campaign_id');
        // Switch and budget are only needed where they can be changed.
        $now = config('growvia.meta.ads_write') ? array_column($this->get($token, "/{$id}/campaigns", ['fields' => 'id,status,daily_budget', 'limit' => 200])['data'] ?? [], null, 'id') : [];

        return array_map(function ($r) use ($week, $currency, $now) {
            $last = $week[$r['campaign_id'] ?? ''] ?? [];

            $state = $now[$r['campaign_id'] ?? ''] ?? null;

            return ['source' => 'meta_ads', 'campaign_name' => $r['campaign_name'], 'figures' => ($state ? ['ref' => (string) $state['id']] + self::state($state, $currency) : []) + [
                'impressions' => (int) $r['impressions'], 'clicks' => (int) ($r['clicks'] ?? 0), 'spend' => (float) ($r['spend'] ?? 0), 'results' => self::purchases($r['actions'] ?? []), 'sales' => self::purchases($r['action_values'] ?? []),
                'week_views' => (int) ($last['impressions'] ?? 0), 'week_clicks' => (int) ($last['clicks'] ?? 0), 'seen' => isset($last['frequency']) ? round((float) $last['frequency'], 2) : null, 'week_spend' => (float) ($last['spend'] ?? 0), 'week_sales' => self::purchases($last['action_values'] ?? []), 'currency' => $currency,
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

    public function adCurrency(ChannelAccount $account): ?string
    {
        return self::currency($account);
    }

    /** Four parts, made one after the other. The campaign stays paused until all of them exist. */
    public function startAd(ChannelAccount $account, array $ad, string $key): string
    {
        $token = $this->accessToken($account);
        $make = fn (string $what, array $data) => $this->call('Meta', fn ($http) => $http->withHeaders(['X-Client-Idempotent-Key' => "{$key}-{$what}"])->asForm()->post($this->url("/{$account->selected['ads']}/{$what}"), $this->auth($token) + array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $data)))['id'];
        $campaign = $make('campaigns', ['name' => $ad['name'], 'objective' => 'OUTCOME_TRAFFIC', 'status' => 'PAUSED', 'special_ad_categories' => [], 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'daily_budget' => (int) round($ad['budget'] * self::parts($ad['currency']))]);
        $set = $make('adsets', ['name' => $ad['name'], 'campaign_id' => $campaign, 'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'LINK_CLICKS', 'destination_type' => 'WEBSITE', 'status' => 'ACTIVE', 'end_time' => CarbonImmutable::parse($ad['until'], $account->tenant->timezone ?? 'UTC')->endOfDay()->toIso8601String(),
            'targeting' => ['geo_locations' => ['countries' => [$ad['country']]], 'targeting_automation' => ['advantage_audience' => 1]]] + ($ad['payer'] ? ['dsa_beneficiary' => $ad['payer'], 'dsa_payor' => $ad['payer']] : []));
        $creative = $make('adcreatives', ['name' => $ad['name'], 'object_story_spec' => ['page_id' => $ad['page'], 'link_data' => ['message' => $ad['text'], 'name' => $ad['title'], 'link' => $ad['link'], 'picture' => $ad['image_url'], 'call_to_action' => ['type' => 'SHOP_NOW', 'value' => ['link' => $ad['link']]]]]]);
        $make('ads', ['name' => $ad['name'], 'adset_id' => $set, 'creative' => ['creative_id' => $creative], 'status' => 'ACTIVE']);
        $this->post($token, '/'.self::number((string) $campaign), ['status' => 'ACTIVE']);

        return (string) $campaign;
    }

    public function advice(ChannelAccount $account): array
    {
        $rows = $this->get($this->accessToken($account), "/{$account->selected['ads']}/insights", ['level' => 'account', 'breakdowns' => 'publisher_platform,platform_position', 'fields' => 'clicks,spend,actions,action_values', 'date_preset' => 'last_30d', 'limit' => 100])['data'] ?? [];

        return ['places' => array_map(function ($r) use ($account) {
            [$where, $spot] = [str_replace('_', ' ', $r['publisher_platform'] ?? ''), str_replace('_', ' ', $r['platform_position'] ?? '')];

            return ['name' => ucfirst(str_starts_with($spot, $where) ? $spot : trim("{$where} {$spot}")), 'clicks' => (int) ($r['clicks'] ?? 0), 'spend' => (float) ($r['spend'] ?? 0), 'results' => self::purchases($r['actions'] ?? []), 'sales' => self::purchases($r['action_values'] ?? []), 'currency' => self::currency($account)];
        }, $rows)];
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

    private function post(string $token, string $path, array $data): array
    {
        return $this->call('Meta', fn ($http) => $http->asForm()->post($this->url($path), $this->auth($token) + $data));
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
