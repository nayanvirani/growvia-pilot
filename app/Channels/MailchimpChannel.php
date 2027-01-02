<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;

/** Sends to audiences managed in Mailchimp, where consent and unsubscribes are recorded. */
class MailchimpChannel implements Channel, SendsToGroups
{
    use ApiCalls;

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://login.mailchimp.com/oauth2/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => config('growvia.mailchimp.client_id'), 'redirect_uri' => $redirect, 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $json = $this->call('Mailchimp', fn ($http) => $http->asForm()->post('https://login.mailchimp.com/oauth2/token', ['grant_type' => 'authorization_code', 'client_id' => config('growvia.mailchimp.client_id'), 'client_secret' => config('growvia.mailchimp.client_secret'), 'redirect_uri' => $redirect, 'code' => $code]));
        $tokens = $this->tokens(['expires_in' => null] + $json); // Mailchimp tokens do not expire.
        $meta = $this->call('Mailchimp', fn ($http) => $http->withToken($tokens['credentials']['access_token'], 'OAuth')->get('https://login.mailchimp.com/oauth2/metadata'));
        if (! preg_match('/^[a-z]{2}\d{1,4}$/', $meta['dc'] ?? '')) {
            throw new ConnectorException('Mailchimp did not return a server name.', 'validation');
        }
        $tokens['credentials']['dc'] = $meta['dc'];

        return ['external_id' => (string) ($meta['user_id'] ?? $meta['accountname']), 'name' => $meta['accountname'] ?? 'Mailchimp'] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $lists = $this->api($account, 'get', '/lists', ['count' => 200, 'fields' => 'lists.id,lists.name,lists.campaign_defaults,lists.stats.member_count'])['lists'] ?? [];

        return ['publish' => array_map(fn ($l) => ['id' => $l['id'], 'name' => $l['name'].' ('.($l['stats']['member_count'] ?? 0).' subscribers)', 'from_name' => $l['campaign_defaults']['from_name'] ?? '', 'reply_to' => $l['campaign_defaults']['from_email'] ?? ''], $lists)];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        $list = collect($account->options['publish'] ?? [])->firstWhere('id', $post['target']);
        if (! $list || ! $list['from_name'] || ! $list['reply_to']) {
            throw new ConnectorException('The audience has no default sender. Set one in Mailchimp, then refresh the connection.', 'validation');
        }
        $campaign = $this->api($account, 'post', '/campaigns', ['type' => 'regular', 'recipients' => ['list_id' => $post['target']] + (isset($post['segment']) ? ['segment_opts' => ['saved_segment_id' => (int) $post['segment']]] : []), 'settings' => ['subject_line' => $post['title'], 'title' => $post['title'], 'from_name' => $list['from_name'], 'reply_to' => $list['reply_to']]]);
        $html = EmailHtml::body($post).'<p style="font-family:Arial,sans-serif;font-size:12px;color:#666;max-width:600px;margin:auto">*|LIST:ADDRESSLINE|*<br><a href="*|UNSUB|*">Unsubscribe</a></p>';
        $this->api($account, 'put', "/campaigns/{$campaign['id']}/content", ['html' => $html]);
        $check = $this->api($account, 'get', "/campaigns/{$campaign['id']}/send-checklist");
        if (! ($check['is_ready'] ?? false)) {
            $problem = collect($check['items'] ?? [])->firstWhere('type', 'error')['details'] ?? 'Mailchimp says the campaign is not ready.';
            throw new ConnectorException("Not sent. {$problem} A draft is in Mailchimp.", 'validation');
        }
        $this->api($account, 'post', "/campaigns/{$campaign['id']}/actions/send");

        return $campaign['archive_url'] ?? null;
    }

    public function metrics(ChannelAccount $account): array
    {
        $reports = $this->api($account, 'get', '/reports', ['count' => 200, 'since_send_time' => now()->subDays(30)->toIso8601String()])['reports'] ?? [];

        return array_map(fn ($r) => ['source' => 'mailchimp', 'campaign_name' => $r['campaign_title'] ?? $r['subject_line'] ?? 'Untitled', 'figures' => ['sent' => (int) $r['emails_sent'], 'opens' => (int) ($r['opens']['unique_opens'] ?? 0), 'clicks' => (int) ($r['clicks']['unique_clicks'] ?? 0), 'unsubscribed' => (int) ($r['unsubscribed'] ?? 0), 'bounced' => (int) array_sum(array_intersect_key($r['bounces'] ?? [], ['hard_bounces' => 1, 'soft_bounces' => 1, 'syntax_errors' => 1])), 'complaints' => (int) ($r['abuse_reports'] ?? 0)]], $reports);
    }

    public function group(ChannelAccount $account, string $audience, string $name, array $people): string
    {
        return (string) $this->api($account, 'post', '/lists/'.rawurlencode($audience).'/segments', ['name' => $name, 'static_segment' => array_column($people, 'email')])['id'];
    }

    /**
     * Adds up to 500 people who agreed. Existing members are left alone, so nobody who unsubscribed comes back.
     *
     * @param  list<Contact>  $people
     * @return array{added: int, refused: int}
     */
    public function addMembers(ChannelAccount $account, string $audience, array $people): array
    {
        $members = array_map(function (Contact $c) {
            [$first, $last] = array_pad(explode(' ', (string) $c->name, 2), 2, '');

            return ['email_address' => $c->email, 'status' => 'subscribed'] + ($first !== '' ? ['merge_fields' => array_filter(['FNAME' => $first, 'LNAME' => $last])] : []);
        }, $people);
        $result = $this->api($account, 'post', '/lists/'.rawurlencode($audience), ['members' => $members, 'update_existing' => false]);

        return ['added' => (int) ($result['total_created'] ?? 0), 'refused' => (int) ($result['error_count'] ?? 0)];
    }

    private function api(ChannelAccount $account, string $method, string $path, array $data = []): array
    {
        return $this->call('Mailchimp', fn ($http) => $http->withToken($account->credentials['access_token'])->{$method}("https://{$account->credentials['dc']}.api.mailchimp.com/3.0{$path}", $data));
    }
}
