<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ShopifyConnector implements Connector, VariantPrices
{
    private int $pageSize = 50;

    private const DOMAIN = '/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/';

    public function capabilities(): array
    {
        return ['product_read', 'product_write', 'order_read', 'webhooks'];
    }

    public static function validDomain(string $shop): bool
    {
        return (bool) preg_match(self::DOMAIN, $shop);
    }

    public function authorizeUrl(string $shop, string $state): string
    {
        return "https://{$shop}/admin/oauth/authorize?".http_build_query([
            'client_id' => config('growvia.shopify.client_id'),
            'scope' => implode(',', array_unique([...preg_split('/[\s,]+/', (string) config('growvia.shopify.scopes'), -1, PREG_SPLIT_NO_EMPTY), ...(config('growvia.shopify.customers') ? ['read_customers'] : [])])),
            'redirect_uri' => url('/integrations/shopify/callback'),
            'state' => $state,
        ]);
    }

    /** Validates the HMAC Shopify puts on the OAuth redirect. */
    public function validCallback(array $query): bool
    {
        $hmac = (string) ($query['hmac'] ?? '');
        unset($query['hmac'], $query['signature']);
        ksort($query);
        $message = implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($query), $query));

        return $hmac !== '' && hash_equals(hash_hmac('sha256', $message, (string) config('growvia.shopify.client_secret')), $hmac);
    }

    /** @return array{credentials: array, scopes: list<string>, expires_at: mixed} */
    public function exchangeCode(string $shop, string $code): array
    {
        return $this->token($shop, ['code' => $code, 'expiring' => 1]);
    }

    public function testConnection(Integration $integration): array
    {
        return $this->graphql($integration, '{ shop { name currencyCode } }')['shop'];
    }

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $data = $this->pageOf($integration, 'products', <<<'GQL'
            query($first: Int!, $after: String, $query: String) {
              products(first: $first, after: $after, query: $query) {
                pageInfo { hasNextPage endCursor }
                nodes {
                  id title descriptionHtml status totalInventory tracksInventory onlineStoreUrl vendor productType
                  seo { title description }
                  collections(first: 10) { nodes { title } }
                  media(first: 10) { nodes { preview { image { url } } } }
                  variants(first: 50) { nodes { id title sku price inventoryQuantity } }
                }
              }
            }
            GQL, $cursor, $since);

        return new Page(array_map($this->product(...), $data['nodes']), $data['pageInfo']['hasNextPage'] ? $data['pageInfo']['endCursor'] : null);
    }

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $customer = $this->knowsCustomers($integration) ? 'customer { '.self::CUSTOMER.' }' : '';
        $data = $this->pageOf($integration, 'orders', str_replace('#customer', $customer, <<<'GQL'
            query($first: Int!, $after: String, $query: String) {
              orders(first: $first, after: $after, query: $query) {
                pageInfo { hasNextPage endCursor }
                nodes { id customAttributes { key value } #customer
                  createdAt cancelledAt fulfillments(first: 10) { status createdAt deliveredAt estimatedDeliveryAt }
                  displayFinancialStatus currentTotalPriceSet { shopMoney { amount currencyCode } } currentTotalDiscountsSet { shopMoney { amount } }
                  lineItems(first: 50) { nodes { title quantity currentQuantity product { id } discountedTotalSet { shopMoney { amount } } } } }
              }
            }
            GQL), $cursor, $since);

        return new Page(array_map(fn ($o) => [
            'external_id' => $o['id'],
            'total' => $o['currentTotalPriceSet']['shopMoney']['amount'],
            'currency' => $o['currentTotalPriceSet']['shopMoney']['currencyCode'],
            'discount' => $o['currentTotalDiscountsSet']['shopMoney']['amount'] ?? null,
            'status' => strtolower($o['displayFinancialStatus'] ?? 'unknown'),
            'placed_at' => $o['createdAt'],
            'cancelled_at' => $o['cancelledAt'] ?? null,
            ...self::sending(array_filter($o['fulfillments'] ?? [], fn ($f) => ! in_array($f['status'] ?? '', ['CANCELLED', 'ERROR', 'FAILURE'], true))),
            'visit' => collect($o['customAttributes'] ?? [])->firstWhere('key', '_cp_visit')['value'] ?? null,
            ...(array_key_exists('customer', $o) ? self::person($o['customer']) : []),
            // The sum still includes returned pieces, so only the part that was kept counts.
            'lines' => array_map(fn ($l) => ['product_ref' => $l['product']['id'] ?? null, 'title' => $l['title'], 'quantity' => $l['currentQuantity'], 'total' => round($l['discountedTotalSet']['shopMoney']['amount'] * $l['currentQuantity'] / max(1, $l['quantity']), 2)], $o['lineItems']['nodes'] ?? []),
        ], $data['nodes']), $data['pageInfo']['hasNextPage'] ? $data['pageInfo']['endCursor'] : null);
    }

    private const CUSTOMER = 'displayName defaultEmailAddress { emailAddress marketingState }';

    /** Shopify must have approved the app for customer data, and the shop must have allowed it. Asking without that would stop all orders. */
    private function knowsCustomers(Integration $integration): bool
    {
        return config('growvia.shopify.customers') && in_array('read_customers', $integration->scopes ?? [], true);
    }

    /** @return array{email: ?string, name: ?string, agreed: ?bool} "agreed" is null when the person never said yes or no */
    private static function person(?array $c): array
    {
        $mail = $c['defaultEmailAddress'] ?? [];

        return ['email' => $mail['emailAddress'] ?? null, 'name' => $c['displayName'] ?? null, 'agreed' => match ($mail['marketingState'] ?? '') {
            'SUBSCRIBED' => true, 'UNSUBSCRIBED' => false, default => null
        }];
    }

    /** Baskets left in the last two days by people with an e-mail address. */
    public function fetchBaskets(Integration $integration): array
    {
        if (! $this->knowsCustomers($integration)) {
            return [];
        }
        $rows = $this->graphql($integration, 'query($query: String) { abandonedCheckouts(first: 100, sortKey: CREATED_AT, reverse: true, query: $query) { nodes { id updatedAt completedAt customer { '.self::CUSTOMER.' } } } }', ['query' => 'created_at:>='.now()->subDays(2)->utc()->format('Y-m-d\TH:i:s\Z')])['abandonedCheckouts']['nodes'];

        return array_map(fn ($b) => ['external_id' => $b['id'], 'left_at' => $b['updatedAt'], 'done' => $b['completedAt'] !== null] + self::person($b['customer']), $rows);
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        $input = ['id' => $product->external_id];
        if (isset($changes['title'])) {
            $input['title'] = $changes['title'];
        }
        if (isset($changes['description'])) {
            $input['descriptionHtml'] = nl2br(e($changes['description']), false);
        }
        $seo = array_filter(['title' => $changes['meta_title'] ?? null, 'description' => $changes['meta_description'] ?? null]);
        if ($seo) {
            $input['seo'] = $seo;
        }
        $this->update($integration, $input);
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        $p = $this->graphql($integration, 'query($id: ID!) { product(id: $id) { title descriptionHtml seo { title description } } }', ['id' => $product->external_id])['product']
            ?? throw new ConnectorException('This product is no longer in your store.', 'validation');

        return ['title' => $p['title'], 'description' => $p['descriptionHtml'] ?? '', 'meta_title' => $p['seo']['title'] ?? '', 'meta_description' => $p['seo']['description'] ?? ''];
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->update($integration, ['id' => $product->external_id, 'title' => $listing['title'], 'descriptionHtml' => $listing['description'], 'seo' => ['title' => $listing['meta_title'], 'description' => $listing['meta_description']]]);
    }

    public function readPrice(Integration $integration, Product $product): float
    {
        return (float) $this->onlyVariant($integration, $product)['price'];
    }

    public function writePrice(Integration $integration, Product $product, string $price): void
    {
        $this->writeVariantPrice($integration, $product, $this->onlyVariant($integration, $product)['id'], $price);
    }

    public function readVariantPrice(Integration $integration, Product $product, string $variant): float
    {
        $v = $this->graphql($integration, 'query($id: ID!) { productVariant(id: $id) { price product { id } } }', ['id' => $variant])['productVariant'] ?? null;

        return ($v['product']['id'] ?? null) === $product->external_id ? (float) $v['price'] : throw new ConnectorException('This variant is no longer in your store.', 'validation');
    }

    public function writeVariantPrice(Integration $integration, Product $product, string $variant, string $price): void
    {
        $result = $this->graphql($integration, 'mutation($productId: ID!, $variants: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $productId, variants: $variants) { userErrors { field message } } }',
            ['productId' => $product->external_id, 'variants' => [['id' => $variant, 'price' => $price]]]);
        $this->assertNoUserErrors($result['productVariantsBulkUpdate']);
    }

    private function onlyVariant(Integration $integration, Product $product): array
    {
        $p = $this->graphql($integration, 'query($id: ID!) { product(id: $id) { variants(first: 2) { nodes { id price } } } }', ['id' => $product->external_id])['product']
            ?? throw new ConnectorException('This product is no longer in your store.', 'validation');

        return count($p['variants']['nodes']) === 1 ? $p['variants']['nodes'][0] : throw new ConnectorException('This product has variants with their own prices. Change them in your shop.', 'validation');
    }

    private function update(Integration $integration, array $input): void
    {
        $result = $this->graphql($integration, 'mutation($product: ProductUpdateInput!) { productUpdate(product: $product) { userErrors { field message } } }', ['product' => $input]);
        $this->assertNoUserErrors($result['productUpdate']);
    }

    public function registerWebhooks(Integration $integration, string $url): void
    {
        // Product and order events are used as a "something changed" signal that starts an incremental sync.
        foreach (['PRODUCTS_CREATE', 'PRODUCTS_UPDATE', 'ORDERS_CREATE', 'ORDERS_UPDATED', 'APP_UNINSTALLED'] as $topic) {
            $result = $this->graphql($integration, 'mutation($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) { webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) { userErrors { field message } } }', ['topic' => $topic, 'webhookSubscription' => ['uri' => $url]]);
            $errors = $result['webhookSubscriptionCreate']['userErrors'];
            if ($errors && ! str_contains($errors[0]['message'], 'already been taken')) {
                $this->assertNoUserErrors($result['webhookSubscriptionCreate']);
            }
        }
    }

    public function verifyWebhook(Integration $integration, Request $request): ?array
    {
        $secret = (string) config('growvia.shopify.client_secret');
        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));
        if ($secret === '' || ! hash_equals($expected, (string) $request->header('X-Shopify-Hmac-Sha256')) || $request->header('X-Shopify-Shop-Domain') !== $integration->store->domain) {
            return null;
        }

        return [(string) $request->header('X-Shopify-Webhook-Id'), (string) $request->header('X-Shopify-Topic')];
    }

    public function parseWebhook(string $topic, array $payload): ?array
    {
        return match (true) {
            $topic === 'app/uninstalled' => ['resource' => 'uninstalled'],
            str_starts_with($topic, 'products/'), str_starts_with($topic, 'orders/') => ['resource' => 'resync'],
            default => null,
        };
    }

    public function revoke(Integration $integration): void
    {
        $token = $integration->credentials['access_token'] ?? null;
        if ($token) {
            $this->http()->withHeaders(['X-Shopify-Access-Token' => $token])->delete("https://{$integration->store->domain}/admin/api_permissions/current.json");
        }
    }

    private function product(array $p): array
    {
        $variants = $p['variants']['nodes'];

        return [
            'external_id' => $p['id'],
            'sku' => ($variants[0]['sku'] ?? '') ?: null,
            'title' => $p['title'],
            'description' => trim(html_entity_decode(strip_tags($p['descriptionHtml'] ?? ''))),
            'meta_title' => $p['seo']['title'] ?? null,
            'meta_description' => $p['seo']['description'] ?? null,
            'price' => $variants[0]['price'] ?? null,
            'stock' => ($p['tracksInventory'] ?? false) ? $p['totalInventory'] : null,
            'status' => strtolower($p['status']) === 'active' ? 'active' : 'draft',
            'url' => $p['onlineStoreUrl'] ?? null,
            'collections' => array_column($p['collections']['nodes'] ?? [], 'title'),
            'images' => array_values(array_filter(array_map(fn ($m) => $m['preview']['image']['url'] ?? null, $p['media']['nodes']))),
            'variants' => count($variants),
            // A product without choices has one variant called "Default Title".
            'options' => count($variants) > 1 ? array_map(fn ($v) => ['id' => $v['id'], 'title' => $v['title'], 'sku' => $v['sku'] ?: null, 'price' => $v['price'], 'stock' => ($p['tracksInventory'] ?? false) ? $v['inventoryQuantity'] : null], $variants) : null,
            'specs' => array_values(array_filter([['name' => 'Vendor', 'value' => $p['vendor'] ?? ''], ['name' => 'Type', 'value' => $p['productType'] ?? '']], fn ($a) => $a['value'] !== '')),
        ];
    }

    private function since(?CarbonInterface $since): ?string
    {
        return $since ? "updated_at:>='".$since->copy()->utc()->toIso8601ZuluString()."'" : null;
    }

    /** Shopify refuses queries above a cost it works out itself. Then smaller pages are read, also for the rest of this sync. */
    private function pageOf(Integration $integration, string $what, string $query, ?string $cursor, ?CarbonInterface $since): array
    {
        while (true) {
            try {
                return $this->graphql($integration, $query, ['first' => $this->pageSize, 'after' => $cursor, 'query' => $this->since($since)])[$what];
            } catch (ConnectorException $e) {
                if ($e->type !== 'too_big' || $this->pageSize <= 3) {
                    throw $e;
                }
                $this->pageSize = intdiv($this->pageSize, 2);
            }
        }
    }

    private function graphql(Integration $integration, string $query, array $variables = []): array
    {
        $url = "https://{$integration->store->domain}/admin/api/".config('growvia.shopify.version').'/graphql.json';
        try {
            $response = $this->http()->withHeaders(['X-Shopify-Access-Token' => $this->accessToken($integration)])
                ->post($url, ['query' => $query, 'variables' => (object) $variables]);
        } catch (ConnectionException) {
            throw new ConnectorException('Shopify did not respond.', 'retryable');
        }
        if (! $response->successful()) {
            throw ConnectorException::fromResponse('Shopify', $response);
        }
        // GraphQL reports throttling and permission problems with HTTP 200.
        if ($errors = $response->json('errors')) {
            $code = $errors[0]['extensions']['code'] ?? '';
            throw new ConnectorException('Shopify: '.($errors[0]['message'] ?? 'unknown error'), match ($code) {
                'THROTTLED' => 'rate_limit', 'MAX_COST_EXCEEDED' => 'too_big', 'ACCESS_DENIED' => 'permission', 'INTERNAL_SERVER_ERROR' => 'retryable', default => 'validation',
            });
        }

        return $response->json('data');
    }

    private function accessToken(Integration $integration): string
    {
        if (! $integration->expires_at || $integration->expires_at->gt(now()->addMinutes(5))) {
            return $integration->credentials['access_token'];
        }

        // Each refresh replaces the refresh token, so only one process may do it.
        return Cache::lock("shopify-refresh:{$integration->id}", 30)->block(20, function () use ($integration) {
            $integration->refresh();
            if ($integration->expires_at?->gt(now()->addMinutes(5))) {
                return $integration->credentials['access_token'];
            }
            $integration->update($this->token($integration->store->domain, [
                'grant_type' => 'refresh_token', 'refresh_token' => $integration->credentials['refresh_token'] ?? '',
            ]));

            return $integration->credentials['access_token'];
        });
    }

    private function token(string $shop, array $params): array
    {
        try {
            $response = $this->http()->asForm()->post("https://{$shop}/admin/oauth/access_token", [
                'client_id' => config('growvia.shopify.client_id'), 'client_secret' => config('growvia.shopify.client_secret'),
            ] + $params);
        } catch (ConnectionException) {
            throw new ConnectorException('Shopify did not respond.', 'retryable');
        }
        if (! $response->successful() || ! $response->json('access_token')) {
            throw $response->serverError() ? ConnectorException::fromResponse('Shopify', $response) : new ConnectorException('Shopify did not accept the authorization. Reconnect the store.', 'revoked');
        }

        return [
            'credentials' => ['access_token' => $response->json('access_token'), 'refresh_token' => $response->json('refresh_token')],
            'scopes' => explode(',', (string) $response->json('scope')),
            'expires_at' => $response->json('expires_in') ? now()->addSeconds((int) $response->json('expires_in')) : null,
        ];
    }

    private function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(8)->acceptJson()->withoutRedirecting();
    }

    private function assertNoUserErrors(array $payload): void
    {
        if ($payload['userErrors'] ?? []) {
            throw new ConnectorException('Shopify: '.$payload['userErrors'][0]['message'], 'validation');
        }
    }

    /** An order can leave in several parcels. It is sent with the first and has arrived with the last. */
    private static function sending(array $parcels): array
    {
        $days = fn (string $key) => array_values(array_filter(array_column($parcels, $key)));
        $arrived = $days('deliveredAt');

        return ['sent_at' => $parcels ? min($days('createdAt') ?: [null]) : null, 'arrive_by' => $days('estimatedDeliveryAt') ? max($days('estimatedDeliveryAt')) : null, 'arrived_at' => $arrived && count($arrived) === count($parcels) ? max($arrived) : null];
    }
}
