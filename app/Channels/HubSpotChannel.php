<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use Illuminate\Http\Client\Response;

/** Companies in HubSpot. Nothing is published there, and nothing is ever deleted. */
class HubSpotChannel implements Channel
{
    use ApiCalls;

    private const API = 'https://api.hubapi.com';

    private const SCOPES = 'oauth crm.objects.companies.read crm.objects.companies.write';

    private const FIELDS = ['name', 'domain', 'country', 'description', 'lifecyclestage'];

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://app.hubspot.com/oauth/authorize?'.http_build_query(['client_id' => config('growvia.hubspot.client_id'), 'redirect_uri' => $redirect, 'scope' => self::SCOPES, 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $json = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        if (empty($json['hub_id'])) {
            throw new ConnectorException('HubSpot did not return an account.', 'validation');
        }

        return ['external_id' => (string) $json['hub_id'], 'name' => "HubSpot {$json['hub_id']}"] + $this->tokens($json) + (is_array($json['scopes'] ?? null) ? ['scopes' => $json['scopes']] : []);
    }

    public function options(ChannelAccount $account): array
    {
        return [];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        throw new ConnectorException('Nothing can be published to HubSpot.', 'validation');
    }

    public function metrics(ChannelAccount $account): array
    {
        $this->accessToken($account); // So that a connection somebody ended is noticed.

        return [];
    }

    /**
     * The company as HubSpot knows it: by its number, else by its web address, else by exactly its name.
     *
     * @return array{id: string, properties: array<string, ?string>}|null
     */
    public function find(ChannelAccount $account, ?string $id, ?string $domain, string $name): ?array
    {
        if ($id) {
            try {
                return $this->company($this->api($account, fn ($http) => $http->get($this->url('/'.rawurlencode($id)), ['properties' => implode(',', self::FIELDS)]), $status));
            } catch (ConnectorException $e) {
                if ($status !== 404) {
                    throw $e;
                }
            }
        }
        $found = $this->api($account, fn ($http) => $http->post($this->url('/search'), ['filterGroups' => [['filters' => [['propertyName' => $domain ? 'domain' : 'name', 'operator' => 'EQ', 'value' => $domain ?: $name]]]], 'properties' => self::FIELDS, 'limit' => 2]))['results'] ?? [];

        // Two companies of the same name: nobody can tell which one is meant.
        if (! $domain && count($found) > 1) {
            throw new ConnectorException("HubSpot has more than one company with the name {$name}. Add the website of the company first.", 'validation');
        }

        return $found ? $this->company($found[0]) : null;
    }

    /** @param array<string, string> $fields */
    public function save(ChannelAccount $account, ?string $id, array $fields): string
    {
        return (string) $this->api($account, fn ($http) => $id ? $http->patch($this->url('/'.rawurlencode($id)), ['properties' => $fields]) : $http->post($this->url(), ['properties' => $fields]))['id'];
    }

    public static function address(ChannelAccount $account, string $id): string
    {
        return "https://app.hubspot.com/contacts/{$account->external_id}/record/0-2/{$id}";
    }

    private function company(array $json): array
    {
        return ['id' => (string) $json['id'], 'properties' => array_intersect_key($json['properties'] ?? [], array_flip(self::FIELDS))];
    }

    private function api(ChannelAccount $account, callable $call, ?int &$status = null): array
    {
        $token = $this->accessToken($account);

        return $this->call('HubSpot', function ($http) use ($call, $token, &$status): Response {
            $response = $call($http->withToken($token));
            $status = $response->status();

            return $response;
        });
    }

    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn ($refresh) => $this->tokens($this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh])));
    }

    private function grant(array $params): array
    {
        return $this->call('HubSpot', fn ($http) => $http->asForm()->post('https://api.hubspot.com/oauth/'.config('growvia.hubspot.version').'/token', $params + ['client_id' => config('growvia.hubspot.client_id'), 'client_secret' => config('growvia.hubspot.client_secret')]));
    }

    private function url(string $path = ''): string
    {
        return self::API.'/crm/objects/'.config('growvia.hubspot.version')."/companies{$path}";
    }
}
