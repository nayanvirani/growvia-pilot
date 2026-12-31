<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/** Alibaba.com open platform, Product V2 API. It has no order list for sellers, so only products sync. */
class AlibabaConnector implements Connector
{
    use ApiCalls;

    public function capabilities(): array
    {
        return ['product_read', 'product_write'];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier): string
    {
        return config('growvia.alibaba.authorize_url').'?'.http_build_query(['response_type' => 'code', 'force_auth' => 'true', 'client_id' => config('growvia.alibaba.client_id'), 'redirect_uri' => $redirect, 'state' => $state]);
    }

    /** @return array{name: string, domain: string, currency: string, integration: array} */
    public function connect(string $code, string $redirect, string $verifier): array
    {
        $json = $this->request('/auth/token/create', ['code' => $code]);
        $id = (string) ($json['account_id'] ?? $json['user_info']['user_id'] ?? '');
        if ($id === '') {
            throw new ConnectorException('Alibaba.com did not say which account was connected.', 'validation');
        }

        return ['name' => 'Alibaba.com '.($json['user_info']['loginId'] ?? $id), 'domain' => "alibaba.com/{$id}", 'currency' => 'USD', 'integration' => $this->tokens($json) + ['scopes' => ['products']]];
    }

    public function testConnection(Integration $integration): array
    {
        return $this->api($integration, '/alibaba/icbu/product/search/v2', ['page_index' => '1', 'page_size' => '1']);
    }

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $index = (int) ($cursor ?? 1);
        $json = $this->api($integration, '/alibaba/icbu/product/search/v2', ['page_index' => (string) $index, 'page_size' => '20']);
        $items = array_map(function ($p) {
            $basic = $p['basic_info'] ?? [];
            $trade = $p['trade_info'] ?? [];
            $sku = $p['sku_info'][0] ?? [];

            return [
                'external_id' => (string) $basic['product_id'],
                'sku' => ($basic['model_number'] ?? null) ?: ($sku['sku_code'] ?? null),
                'title' => $basic['title'] ?? '',
                'description' => trim(html_entity_decode(strip_tags($basic['description'] ?? ''))),
                'price' => $trade['price']['range_price']['min_price'] ?? $trade['price']['tiered_price'][0]['price'] ?? $sku['sku_price']['price'] ?? null,
                'currency' => $trade['price']['currency'] ?? $sku['sku_price']['currency'] ?? 'USD',
                'stock' => $trade['inventory'] ?? null,
                'status' => ($basic['status'] ?? '') === 'online' ? 'active' : 'draft',
                'images' => array_values(array_filter(array_map(fn ($i) => $i['image_url'] ?? null, $basic['product_images'] ?? []))),
                'specs' => array_map(fn ($a) => ['name' => $a['attribute_name'] ?? '', 'value' => $a['attribute_value'] ?? ''], $p['category_info']['attributes'] ?? []),
            ];
        }, $json['product_info'] ?? []);

        return new Page($items, $items && $index < (int) ($json['page']['total_page'] ?? 0) ? (string) ($index + 1) : null);
    }

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        return new Page([], null);
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        return null; // Their documents do not say whether the text comes back complete, so no undo is promised.
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        throw new ConnectorException('Alibaba.com changes cannot be undone from here.', 'validation');
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        if (mb_strlen($changes['title'] ?? '') > 128) {
            throw new ConnectorException('Alibaba.com titles can have at most 128 characters. Shorten the title and send it for approval again.', 'validation');
        }
        $this->api($integration, '/alibaba/icbu/product/update/v2', ['product_info' => json_encode([
            'basic_info' => ['product_id' => (int) $product->external_id] + array_intersect_key($changes, ['title' => 1, 'description' => 1]),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    public function registerWebhooks(Integration $integration, string $url): void {}

    public function verifyWebhook(Integration $integration, Request $request): ?array
    {
        return null;
    }

    public function parseWebhook(string $topic, array $payload): ?array
    {
        return null;
    }

    public function revoke(Integration $integration): void {}

    private function api(Integration $integration, string $path, array $params): array
    {
        $token = $this->token($integration, fn ($refresh) => $this->tokens($this->request('/auth/token/refresh', ['refresh_token' => $refresh])));

        return $this->request($path, $params, $token);
    }

    private function request(string $path, array $params, ?string $token = null): array
    {
        $common = array_filter(['app_key' => config('growvia.alibaba.client_id'), 'timestamp' => (string) now()->getTimestampMs(), 'sign_method' => 'sha256', 'access_token' => $token]);
        $common['sign'] = self::sign($path, $common + $params, (string) config('growvia.alibaba.client_secret'));
        $json = $this->call('Alibaba.com', fn ($http) => $http->asForm()->post(rtrim(config('growvia.alibaba.gateway'), '/').'/rest'.$path.'?'.http_build_query($common), $params));
        $code = (string) ($json['code'] ?? '0');
        if ($code !== '0' || ($json['success'] ?? true) === false) {
            throw new ConnectorException('Alibaba.com: '.($json['message'] ?? $code), match (true) {
                str_contains($code, 'AccessToken') => 'revoked', str_contains($code, 'CallLimit') => 'rate_limit', str_starts_with((string) ($json['msg_code'] ?? ''), 'S_') => 'retryable', default => 'validation',
            });
        }

        return $json;
    }

    /** API path, then every parameter name and value in name order, signed with the app secret. */
    public static function sign(string $path, array $params, string $secret): string
    {
        ksort($params, SORT_STRING);
        $text = $path;
        foreach ($params as $name => $value) {
            $text .= $value === '' ? '' : $name.$value;
        }

        return strtoupper(hash_hmac('sha256', $text, $secret));
    }
}
