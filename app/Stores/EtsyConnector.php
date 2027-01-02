<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

class EtsyConnector implements Connector, ReadsReviews
{
    use ApiCalls;

    private const BASE = 'https://openapi.etsy.com/v3/application';

    private const TOKEN = 'https://api.etsy.com/v3/public/oauth/token';

    private const SIZE = 100;

    public function capabilities(): array
    {
        return ['product_read', 'product_write', 'order_read'];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier): string
    {
        return 'https://www.etsy.com/oauth/connect?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('growvia.etsy.client_id'), 'redirect_uri' => $redirect, 'scope' => 'listings_r listings_w shops_r transactions_r', 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /** @return array{name: string, domain: string, currency: string, integration: array} */
    public function connect(string $code, string $redirect, string $verifier): array
    {
        $integration = $this->tokens($this->call('Etsy', fn ($http) => $http->asForm()->post(self::TOKEN, [
            'grant_type' => 'authorization_code', 'client_id' => config('growvia.etsy.client_id'), 'redirect_uri' => $redirect, 'code' => $code, 'code_verifier' => $verifier,
        ])));
        $get = fn (string $path) => $this->call('Etsy', fn ($http) => $http->withToken($integration['credentials']['access_token'])->withHeaders($this->key())->get(self::BASE.$path));
        $shopId = $get('/users/me')['shop_id'] ?? null;
        if (! $shopId) {
            throw new ConnectorException('This Etsy account has no shop.', 'validation');
        }
        $shop = $get("/shops/{$shopId}");
        $integration['credentials']['shop_id'] = $shopId;

        return ['name' => $shop['shop_name'], 'domain' => 'etsy.com/shop/'.$shop['shop_name'], 'currency' => $shop['currency_code'], 'integration' => $integration + ['scopes' => ['listings_r', 'listings_w', 'shops_r', 'transactions_r']]];
    }

    public function testConnection(Integration $integration): array
    {
        return $this->api($integration, 'get', '');
    }

    /** Etsy cannot filter listings by change date, so each sync reads all active listings. */
    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        return $this->page($this->api($integration, 'get', '/listings', ['state' => 'active', 'limit' => self::SIZE, 'offset' => (int) $cursor, 'includes' => 'Images,Inventory']), $cursor, fn ($l) => [
            'external_id' => (string) $l['listing_id'],
            'sku' => $l['skus'][0] ?? null,
            'title' => html_entity_decode($l['title'], ENT_QUOTES | ENT_HTML5),
            'description' => html_entity_decode($l['description'] ?? '', ENT_QUOTES | ENT_HTML5),
            'price' => $this->money($l['price'] ?? null),
            'currency' => $l['price']['currency_code'] ?? null,
            'stock' => $l['quantity'] ?? null,
            'status' => 'active',
            'url' => $l['url'] ?? null,
            ...$this->options($l['inventory']['products'] ?? []),
            'images' => array_values(array_filter(array_map(fn ($i) => $i['url_fullxfull'] ?? null, $l['images'] ?? []))),
            'specs' => array_values(array_filter([['name' => 'Materials', 'value' => implode(', ', $l['materials'] ?? [])], ['name' => 'Tags', 'value' => implode(', ', $l['tags'] ?? [])]], fn ($s) => $s['value'] !== '')),
        ]);
    }

    private function options(array $products): array
    {
        $products = array_values(array_filter($products, fn ($p) => ! ($p['is_deleted'] ?? false)));
        if (count($products) < 2) {
            return ['variants' => 0, 'options' => null];
        }

        return ['variants' => count($products), 'options' => array_map(function ($p) {
            $offer = array_find($p['offerings'] ?? [], fn ($o) => ! ($o['is_deleted'] ?? false)) ?? [];

            return ['title' => implode(' / ', array_merge(...array_column($p['property_values'] ?? [], 'values'))), 'sku' => ($p['sku'] ?? '') ?: null, 'price' => $this->money($offer['price'] ?? null), 'stock' => $offer['quantity'] ?? null];
        }, array_slice($products, 0, 100))];
    }

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        // Only totals, the country and what was sold are kept. Buyer names and addresses in the receipt are ignored.
        return $this->page($this->api($integration, 'get', '/receipts', array_filter(['limit' => self::SIZE, 'offset' => (int) $cursor, 'min_last_modified' => $since?->getTimestamp()], fn ($v) => $v !== null)), $cursor, fn ($r) => [
            'external_id' => (string) $r['receipt_id'],
            'total' => $this->money($r['grandtotal']) ?? 0,
            'discount' => isset($r['discount_amt']) ? $this->money($r['discount_amt']) : null,
            'currency' => $r['grandtotal']['currency_code'],
            'status' => mb_strtolower($r['status'] ?? 'unknown'),
            'placed_at' => date(DATE_ATOM, $r['created_timestamp'] ?? $r['create_timestamp']),
            'sent_at' => self::first([...array_column($r['shipments'] ?? [], 'shipment_notification_timestamp'), ...array_column($r['transactions'] ?? [], 'shipped_timestamp')]),
            'send_by' => self::first(array_column($r['transactions'] ?? [], 'expected_ship_date')),
            'country' => $r['country_iso'] ?? null,
            'lines' => array_map(fn ($t) => ['product_ref' => empty($t['listing_id']) ? null : (string) $t['listing_id'], 'title' => html_entity_decode($t['title'] ?? 'Listing', ENT_QUOTES | ENT_HTML5), 'quantity' => (int) $t['quantity'], 'total' => round((float) $this->money($t['price'] ?? null) * $t['quantity'], 2)], $r['transactions'] ?? []),
        ]);
    }

    private static function first(array $times): ?string
    {
        $times = array_filter($times);

        return $times ? date(DATE_ATOM, min($times)) : null;
    }

    /** Etsy gives its reviews no number, so the listing and the moment identify one. */
    public function fetchReviews(Integration $integration): array
    {
        return array_map(fn ($r) => [
            'external_id' => "{$r['listing_id']}-".($r['created_timestamp'] ?? $r['create_timestamp'] ?? 0), 'product_ref' => (string) $r['listing_id'], 'stars' => $r['rating'] ?? null, 'text' => mb_substr(html_entity_decode((string) ($r['review'] ?? ''), ENT_QUOTES | ENT_HTML5), 0, 4000) ?: null,
            'written_on' => ($at = $r['created_timestamp'] ?? $r['create_timestamp'] ?? null) ? date('Y-m-d', $at) : null,
        ], $this->api($integration, 'get', '/reviews', ['limit' => 100])['results'] ?? []);
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        $fields = array_intersect_key($changes, ['title' => 1, 'description' => 1]);
        if (mb_strlen($fields['title'] ?? '') > 140) {
            throw new ConnectorException('Etsy titles can have at most 140 characters. Shorten the title and send it for approval again.', 'validation');
        }
        $this->api($integration, 'patch', "/listings/{$product->external_id}", $fields);
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        $l = $this->api($integration, 'get', "/listings/{$product->external_id}", inShop: false);
        $text = fn (?string $v) => html_entity_decode($v ?? '', ENT_QUOTES | ENT_HTML5); // Etsy sends plain text with its special characters escaped.

        return ['title' => $text($l['title']), 'description' => $text($l['description'] ?? '')];
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->api($integration, 'patch', "/listings/{$product->external_id}", $listing);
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

    public function revoke(Integration $integration): void {} // Erasing the tokens is enough; the seller can also remove the app on Etsy.

    private function api(Integration $integration, string $method, string $path, array $data = [], bool $inShop = true): array
    {
        $token = $this->token($integration, fn ($refresh) => $this->tokens($this->call('Etsy', fn ($http) => $http->asForm()->post(self::TOKEN, [
            'grant_type' => 'refresh_token', 'client_id' => config('growvia.etsy.client_id'), 'refresh_token' => $refresh,
        ]))));

        return $this->call('Etsy', fn ($http) => $http->withToken($token)->withHeaders($this->key())->asForm()->{$method}(self::BASE.($inShop ? "/shops/{$integration->credentials['shop_id']}" : '').$path, $data));
    }

    private function key(): array
    {
        return ['x-api-key' => config('growvia.etsy.client_id').':'.config('growvia.etsy.client_secret')];
    }

    private function page(array $json, ?string $cursor, callable $map): Page
    {
        $next = (int) $cursor + self::SIZE;

        return new Page(array_map($map, $json['results'] ?? []), $next < ($json['count'] ?? 0) && ! empty($json['results']) ? (string) $next : null);
    }

    private function money(?array $money): ?string
    {
        return $money ? number_format($money['amount'] / max(1, $money['divisor']), 2, '.', '') : null;
    }
}
