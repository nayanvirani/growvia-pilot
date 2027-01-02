<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Sleep;

/** E-mail campaigns through Klaviyo, which keeps the record of who unsubscribed. */
class KlaviyoChannel implements Channel, SendsToGroups
{
    use ApiCalls;

    private const API = 'https://a.klaviyo.com';

    private const SCOPES = 'accounts:read campaigns:read campaigns:write lists:read lists:write metrics:read profiles:read profiles:write templates:read templates:write';

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return 'https://www.klaviyo.com/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => config('growvia.klaviyo.client_id'), 'redirect_uri' => $redirect, 'scope' => self::SCOPES, 'state' => $state, 'code_challenge_method' => 'S256', 'code_challenge' => $challenge]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
        $account = $this->call('Klaviyo', fn ($http) => $this->headers($http, $tokens['credentials']['access_token'])->get(self::API.'/api/accounts'))['data'][0] ?? throw new ConnectorException('Klaviyo did not return an account.', 'validation');

        return ['external_id' => $account['id'], 'name' => $account['attributes']['contact_information']['organization_name'] ?: 'Klaviyo'] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $lists = [];
        $sender = $this->api($account, 'get', '/api/accounts')['data'][0]['attributes']['contact_information'] ?? [];
        $next = self::API.'/api/lists';
        for ($page = 0; $next && $page < 20 && str_starts_with($next, self::API.'/'); $page++) {
            $json = $this->api($account, 'get', substr($next, strlen(self::API)));
            foreach ($json['data'] ?? [] as $l) {
                if (! str_contains($l['attributes']['name'] ?? '', self::MARK)) { // Made by this app for one e-mail.
                    $lists[] = ['id' => $l['id'], 'name' => $l['attributes']['name'], 'from_name' => $sender['default_sender_name'] ?? '', 'reply_to' => $sender['default_sender_email'] ?? ''];
                }
            }
            $next = $json['links']['next'] ?? null;
        }

        return ['publish' => $lists];
    }

    private const MARK = '(CommercePilot group)';

    public function publish(ChannelAccount $account, array $post): ?string
    {
        $list = collect($account->options['publish'] ?? [])->firstWhere('id', $post['target']);
        if (! $list || ! $list['from_name'] || ! $list['reply_to']) {
            throw new ConnectorException('Klaviyo has no default sender. Set one under Settings, Organization, then refresh the connection.', 'validation');
        }
        $html = '<html><body>'.EmailHtml::body($post).'<p style="font-size:12px;color:#666;text-align:center">{{ organization.full_address }}<br>{% unsubscribe %}</p></body></html>';
        $template = $this->api($account, 'post', '/api/templates', ['data' => ['type' => 'template', 'attributes' => ['name' => mb_substr($post['title'], 0, 80).' '.now()->format('Y-m-d H:i:s'), 'editor_type' => 'CODE', 'html' => $html]]]);
        $campaign = $this->api($account, 'post', '/api/campaigns', ['data' => ['type' => 'campaign', 'attributes' => [
            'definition' => ['name' => $post['title'], 'send_settings' => ['send_strategy' => 'simple']],
            'audiences' => [['temporary_id' => 'who', 'name' => 'Who gets it', 'included' => [$post['segment'] ?? $post['target']], 'excluded' => []]],
            'messages' => [['audience_temporary_id' => 'who', 'name' => $post['title'], 'variations' => [['definition' => ['name' => 'E-mail', 'details' => ['channel' => 'email', 'template_id' => $template['data']['id'], 'from_label' => $list['from_name'], 'from_email' => $list['reply_to'], 'reply_to_email' => $list['reply_to'], 'subject' => $post['title']]]]]]],
        ]]]);
        $this->api($account, 'post', '/api/campaign-send-jobs', ['data' => ['type' => 'campaign-send-job', 'id' => $campaign['data']['id']]]);

        return 'https://www.klaviyo.com/campaign/'.rawurlencode($campaign['data']['id']).'/reports/overview';
    }

    /** Adding a profile never changes its consent, so nobody who unsubscribed gets e-mails again. */
    public function addMembers(ChannelAccount $account, string $audience, array $people): array
    {
        $this->import($account, $audience, $people);

        return ['added' => count($people), 'refused' => 0];
    }

    public function group(ChannelAccount $account, string $audience, string $name, array $people): string
    {
        $list = $this->api($account, 'post', '/api/lists', ['data' => ['type' => 'list', 'attributes' => ['name' => "{$name} ".self::MARK]]])['data']['id'];
        $jobs = array_map(fn ($part) => $this->import($account, $list, $part), array_chunk($people, 1000));
        // Klaviyo fills the list in the background. Sending too early would leave people out.
        foreach ($jobs as $job) {
            for ($try = 0; ; $try++) {
                $status = $this->api($account, 'get', '/api/profile-bulk-import-jobs/'.rawurlencode($job))['data']['attributes']['status'] ?? '';
                if ($status === 'complete') {
                    break;
                }
                if ($status === 'cancelled' || $try >= 30) {
                    throw new ConnectorException('Klaviyo did not finish the group of people. Nothing was sent.', 'validation');
                }
                Sleep::for(3)->seconds();
            }
        }

        return $list;
    }

    private function import(ChannelAccount $account, string $list, array $people): string
    {
        $profiles = array_map(function (Contact $c) {
            [$first, $last] = array_pad(explode(' ', (string) $c->name, 2), 2, '');

            return ['type' => 'profile', 'attributes' => array_filter(['email' => $c->email, 'first_name' => $first, 'last_name' => $last])];
        }, $people);

        return $this->api($account, 'post', '/api/profile-bulk-import-jobs', ['data' => ['type' => 'profile-bulk-import-job', 'attributes' => ['profiles' => ['data' => $profiles]], 'relationships' => ['lists' => ['data' => [['type' => 'list', 'id' => $list]]]]]])['data']['id'];
    }

    public function metrics(ChannelAccount $account): array
    {
        $metrics = $this->api($account, 'get', '/api/metrics')['data'] ?? [];
        $order = array_find($metrics, fn ($m) => ($m['attributes']['name'] ?? '') === 'Placed Order') ?? $metrics[0] ?? null;
        if (! $order) {
            return [];
        }
        $names = [];
        foreach ($this->api($account, 'get', '/api/campaigns?filter='.rawurlencode("equals(messages.channel,'email')").'&sort=-created_at')['data'] ?? [] as $c) {
            $names[$c['id']] = $c['attributes']['definition']['name'] ?? $c['attributes']['name'] ?? 'Untitled';
        }
        $rows = $this->api($account, 'post', '/api/campaign-values-reports', ['data' => ['type' => 'campaign-values-report', 'attributes' => ['statistics' => ['recipients', 'opens_unique', 'clicks_unique', 'unsubscribe_uniques', 'bounced_or_failed', 'spam_complaints'], 'timeframe' => ['key' => 'last_30_days'], 'conversion_metric_id' => $order['id'], 'group_by' => ['campaign_id', 'campaign_message_id', 'send_channel'], 'filter' => "equals(send_channel,'email')"]]])['data']['attributes']['results'] ?? [];

        return array_map(fn ($r) => ['source' => 'klaviyo', 'campaign_name' => $names[$r['groupings']['campaign_id'] ?? ''] ?? 'Untitled', 'figures' => [
            'sent' => (int) ($r['statistics']['recipients'] ?? 0), 'opens' => (int) ($r['statistics']['opens_unique'] ?? 0), 'clicks' => (int) ($r['statistics']['clicks_unique'] ?? 0), 'unsubscribed' => (int) ($r['statistics']['unsubscribe_uniques'] ?? 0), 'bounced' => (int) ($r['statistics']['bounced_or_failed'] ?? 0), 'complaints' => (int) ($r['statistics']['spam_complaints'] ?? 0),
        ]], $rows);
    }

    private function api(ChannelAccount $account, string $method, string $path, array $data = []): array
    {
        $token = $this->token($account, fn ($refresh) => $this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));

        return $this->call('Klaviyo', fn ($http) => $method === 'get' ? $this->headers($http, $token)->get(self::API.$path) : $this->headers($http, $token)->withBody(json_encode($data), 'application/vnd.api+json')->{$method}(self::API.$path));
    }

    private function headers(PendingRequest $http, string $token): PendingRequest
    {
        return $http->withToken($token)->accept('application/vnd.api+json')->withHeaders(['revision' => config('growvia.klaviyo.version')]);
    }

    private function grant(array $params): array
    {
        return $this->tokens($this->call('Klaviyo', fn ($http) => $http->withBasicAuth((string) config('growvia.klaviyo.client_id'), (string) config('growvia.klaviyo.client_secret'))->asForm()->post(self::API.'/oauth/token', $params)));
    }
}
