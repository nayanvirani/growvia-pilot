<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Flipkart for partners. It gives products, orders and prices. Texts can only be changed on the Seller Hub. */
class FlipkartConnector implements Connector, PriceWriter
{
    use ApiCalls;

    private const BASE = 'https://api.flipkart.net';

    /** Flipkart tells details about ten products at a time. */
    private const DETAILS = 10;

    private const STEP = 50;

    private const DAYS = 90;

    /** Orders have to be asked for by where they are. */
    private const LISTS = [
        ['type' => 'preDispatch', 'states' => ['APPROVED', 'PACKING_IN_PROGRESS', 'PACKED', 'FORM_FAILED', 'READY_TO_DISPATCH']],
        ['type' => 'postDispatch', 'states' => ['SHIPPED', 'DELIVERED', 'PICKUP_COMPLETE'], 'shipmentTypes' => ['NORMAL']],
        ['type' => 'postDispatch', 'states' => ['SHIPPED', 'DELIVERED', 'PICKUP_COMPLETE'], 'shipmentTypes' => ['SELF']],
        ['type' => 'cancelled', 'states' => ['CANCELLED'], 'cancellationType' => 'buyerCancellation'],
        ['type' => 'cancelled', 'states' => ['CANCELLED'], 'cancellationType' => 'sellerCancellation'],
        ['type' => 'cancelled', 'states' => ['CANCELLED'], 'cancellationType' => 'marketplaceCancellation'],
    ];

    public function capabilities(): array
    {
        return ['product_read', 'order_read'];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier): string
    {
        return self::BASE.'/oauth-service/oauth/authorize?'.http_build_query(['client_id' => config('growvia.flipkart.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => 'Seller_Api', 'state' => $state]);
    }

    /** @return array{name: string, domain: string, currency: string, integration: array} */
    public function connect(string $code, string $redirect, string $verifier): array
    {
        $integration = $this->signIn(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $this->testConnection(new Integration($integration));

        return ['name' => 'Flipkart', 'domain' => 'seller.flipkart.com', 'currency' => 'INR', 'integration' => $integration];
    }

    public function testConnection(Integration $integration): array
    {
        return $this->api($integration, 'post', '/sellers/listings/v3/search', ['filters' => (object) [], 'page_id' => null]);
    }

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['page' => null, 'done' => 0];
        $list = $this->api($integration, 'post', '/sellers/listings/v3/search', ['filters' => (object) [], 'page_id' => $at['page']]);
        $skus = array_column($list['listings'] ?? [], 'sku_id');
        $items = [];
        foreach (array_chunk(array_slice($skus, $at['done'], self::STEP), self::DETAILS) as $ten) {
            foreach ($this->details($integration, $ten) as $sku => $d) {
                $open = array_filter($d['locations'] ?? [], fn ($l) => ($l['status'] ?? '') === 'ENABLED');
                $items[] = [
                    'external_id' => (string) $sku, 'sku' => (string) $sku, 'title' => ($d['product_title'] ?? '') ?: (string) $sku, 'price' => $d['price']['flipkart_selling_price'] ?? null, 'currency' => $d['price']['currency'] ?? 'INR',
                    'stock' => isset($d['locations']) ? array_sum(array_column($open, 'inventory')) : null, 'status' => ($d['listing_status'] ?? '') === 'ACTIVE' ? 'active' : 'draft', 'url' => $d['product_url'] ?? null,
                ];
            }
        }
        $next = match (true) {
            count($skus) > $at['done'] + self::STEP => ['done' => $at['done'] + self::STEP] + $at,
            ($list['has_more'] ?? false) && ! empty($list['next_page_id']) => ['page' => $list['next_page_id'], 'done' => 0],
            default => null,
        };

        return new Page($items, $next ? json_encode($next) : null);
    }

    /**
     * Flipkart cannot say what changed since yesterday. So the last days are read each time, and once a day a longer
     * period, because an order can come back weeks later. Names and addresses of buyers are ignored.
     */
    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['from' => $this->start($integration, $since), 'to' => now()->toIso8601String(), 'list' => 0, 'next' => null];
        $json = $at['next'] ? $this->api($integration, 'get', $at['next'])
            : $this->api($integration, 'post', '/sellers/v3/shipments/filter/', ['filter' => self::LISTS[$at['list']] + ['orderDate' => ['from' => $at['from'], 'to' => $this->end($at)]], 'pagination' => ['pageSize' => 20], 'sort' => ['field' => 'orderDate', 'order' => 'asc']]);
        $ids = array_values(array_unique(array_column(array_merge(...array_column($json['shipments'] ?? [], 'orderItems')), 'orderId')));
        // One order can be sent in several parcels, so the whole order is read again by its number.
        $shipments = $ids ? $this->api($integration, 'get', '/sellers/v3/shipments', ['orderIds' => implode(',', $ids)])['shipments'] ?? [] : [];
        $orders = [];
        foreach (array_merge(...array_column($shipments, 'orderItems')) as $i) {
            $orders[$i['orderId']][$i['orderItemId']] = $i;
        }
        $end = $this->end($at);
        $next = match (true) {
            ($json['hasMore'] ?? false) && ! empty($json['nextPageUrl']) => ['next' => $this->next($json['nextPageUrl'])] + $at,
            count(self::LISTS) > $at['list'] + 1 => ['list' => $at['list'] + 1, 'next' => null] + $at,
            $end < $at['to'] => ['from' => $end, 'list' => 0, 'next' => null] + $at,
            default => null,
        };

        return new Page(array_map($this->order(...), array_keys($orders), $orders), $next ? json_encode($next) : null);
    }

    private function order(string|int $id, array $items): array
    {
        $state = fn ($i) => strtoupper($i['status'] ?? 'APPROVED');
        $kept = array_filter($items, fn ($i) => ! in_array($state($i), ['CANCELLED', 'RETURNED'], true));
        $sum = fn ($i) => (float) ($i['priceComponents']['totalPrice'] ?? 0);
        $line = fn ($i) => ['product_ref' => $i['sku'] ?? null, 'title' => ($i['title'] ?? '') ?: ($i['sku'] ?? 'Product'), 'quantity' => (int) ($i['quantity'] ?? 1), 'total' => $sum($i)];
        $status = match (true) {
            $kept !== [] => mb_strtolower($state(reset($kept))),
            array_any($items, fn ($i) => $state($i) === 'RETURNED') => 'refunded',
            default => 'cancelled',
        };

        return ['external_id' => (string) $id, 'total' => array_sum(array_map($sum, $kept ?: $items)), 'currency' => 'INR', 'status' => $status, 'placed_at' => min(array_column($items, 'orderDate')), 'lines' => array_map($line, array_values($kept ?: $items))];
    }

    private function start(Integration $integration, ?CarbonInterface $since): string
    {
        $days = match (true) {
            $since === null => self::DAYS,
            Cache::add("flipkart-long-look:{$integration->id}", 1, now()->addHours(20)) => 45,
            default => 3,
        };

        return min(CarbonImmutable::now()->subDays($days), CarbonImmutable::instance($since ?? now()))->toIso8601String();
    }

    /** A week at a time, because one search shows at most 5,000 parcels. */
    private function end(array $at): string
    {
        return min(CarbonImmutable::parse($at['from'])->addWeek(), CarbonImmutable::parse($at['to']))->toIso8601String();
    }

    /** Only the path of the next page is used, so the sign-in never goes to another address. */
    private function next(string $url): string
    {
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $path = str_starts_with($path, '/sellers/') ? $path : '/sellers'.(preg_match('#^/v\d/#', $path) ? '' : '/v3').$path;

        return $path.'?'.parse_url($url, PHP_URL_QUERY);
    }

    public function readPrice(Integration $integration, Product $product): float
    {
        return (float) ($this->detail($integration, $product)['price']['flipkart_selling_price'] ?? throw new ConnectorException('Flipkart shows no price for this product.', 'validation'));
    }

    public function writePrice(Integration $integration, Product $product, string $price): void
    {
        if ((float) $price !== floor((float) $price)) {
            throw new ConnectorException('Flipkart takes prices in whole rupees only. Choose a price without paise.', 'validation');
        }
        $d = $this->detail($integration, $product);
        if ((float) $price > (float) ($d['price']['mrp'] ?? 0)) {
            throw new ConnectorException('The price is higher than the MRP on Flipkart. Change the MRP on the Seller Hub first.', 'validation');
        }
        $sku = $product->external_id;
        $answer = $this->api($integration, 'post', '/sellers/listings/v3/update/price', [$sku => ['product_id' => $d['product_id'], 'price' => ['mrp' => (int) $d['price']['mrp'], 'selling_price' => (int) $price, 'currency' => 'INR']]])[$sku] ?? [];
        if (mb_strtolower($answer['status'] ?? '') === 'failure' || ! $answer) {
            throw new ConnectorException(trim('Flipkart did not accept the price. '.mb_substr(implode(' ', array_column([...($answer['errors'] ?? []), ...($answer['attribute_errors'] ?? [])], 'description')), 0, 400)), 'validation');
        }
    }

    private function detail(Integration $integration, Product $product): array
    {
        return $this->details($integration, [$product->external_id])[$product->external_id] ?? throw new ConnectorException('Flipkart no longer knows this product.', 'validation');
    }

    private function details(Integration $integration, array $skus): array
    {
        return $this->api($integration, 'post', '/sellers/listings/v3/details', ['sku_ids' => $skus])['available'] ?? [];
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        throw new ConnectorException('Flipkart does not let an app change texts. Download the approved text and enter it on the Seller Hub.', 'validation');
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        return null;
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->publishProduct($integration, $product, $listing);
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

    public function revoke(Integration $integration): void {} // Erasing the tokens is enough; the seller can also remove the app on the Seller Hub.

    private function signIn(array $query): array
    {
        return $this->tokens($this->call('Flipkart', fn ($http) => $http->withBasicAuth(config('growvia.flipkart.client_id'), config('growvia.flipkart.client_secret'))->get(self::BASE.'/oauth-service/oauth/token', $query)));
    }

    private function api(Integration $integration, string $method, string $path, array $data = []): array
    {
        $token = $this->token($integration, fn ($refresh) => $this->signIn(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));

        return $this->call('Flipkart', fn ($http) => $method === 'get' ? $http->withToken($token)->get(self::BASE.$path, $data ?: null) : $http->withToken($token)->post(self::BASE.$path, $data));
    }
}
