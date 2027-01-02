<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use App\Support\SafeHttp;
use App\Support\UserError;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

class WooCommerceConnector implements Connector, ReadsReviews, VariantPrices
{
    private const PER_PAGE = 50;

    public function capabilities(): array
    {
        return ['product_read', 'product_write', 'order_read', 'webhooks'];
    }

    public function testConnection(Integration $integration): array
    {
        $this->request($integration, 'get', 'products', ['per_page' => 1]);

        return ['ok' => true];
    }

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        return $this->paginate($integration, 'products', $cursor, $since, fn ($p) => $this->options($integration, $p) + $this->product($p));
    }

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        return $this->paginate($integration, 'orders', $cursor, $since, $this->order(...));
    }

    public function fetchReviews(Integration $integration): array
    {
        return array_map(fn ($r) => [
            'external_id' => (string) $r['id'], 'product_ref' => (string) $r['product_id'], 'stars' => ($r['rating'] ?? 0) ?: null, 'text' => mb_substr(Stores::plain($r['review'] ?? ''), 0, 4000) ?: null, 'written_on' => substr($r['date_created_gmt'] ?? '', 0, 10) ?: null,
        ], $this->request($integration, 'get', 'products/reviews', ['per_page' => 100])->json() ?? []);
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        $body = array_filter([
            'name' => $changes['title'] ?? null,
            'description' => isset($changes['description']) ? nl2br(e($changes['description']), false) : null,
        ], fn ($v) => $v !== null);
        $this->request($integration, 'put', 'products/'.rawurlencode($product->external_id), $body);
    }

    public function shownDescription(Integration $integration, Product $product): string
    {
        return (string) ($this->request($integration, 'get', 'products/'.rawurlencode($product->external_id), ['_fields' => 'id,description'])->json('description') ?? '');
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        // "edit" returns the text as it was typed, before WordPress adds its own formatting.
        $p = $this->request($integration, 'get', 'products/'.rawurlencode($product->external_id), ['context' => 'edit', '_fields' => 'id,name,description'])->json();

        return ['title' => $p['name'], 'description' => $p['description'] ?? ''];
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->request($integration, 'put', 'products/'.rawurlencode($product->external_id), ['name' => $listing['title'], 'description' => $listing['description']]);
    }

    public function readPrice(Integration $integration, Product $product): float
    {
        $p = $this->request($integration, 'get', 'products/'.rawurlencode($product->external_id), ['_fields' => 'id,type,price,regular_price,sale_price'])->json();
        if (! in_array($p['type'] ?? 'simple', ['simple', 'external'], true)) {
            throw new ConnectorException('This product has variants with their own prices. Change them in your shop.', 'validation');
        }

        return self::regular($p);
    }

    private static function regular(array $p): float
    {
        if (($p['sale_price'] ?? '') !== '') {
            throw new ConnectorException('This product has a sale price. Change it in your shop, so that the sale stays right.', 'validation');
        }

        return (float) ($p['regular_price'] ?? $p['price'] ?? 0);
    }

    public function readVariantPrice(Integration $integration, Product $product, string $variant): float
    {
        return self::regular($this->request($integration, 'get', self::variant($product, $variant), ['_fields' => 'id,price,regular_price,sale_price'])->json());
    }

    public function writeVariantPrice(Integration $integration, Product $product, string $variant, string $price): void
    {
        $this->request($integration, 'put', self::variant($product, $variant), ['regular_price' => $price]);
    }

    private static function variant(Product $product, string $variant): string
    {
        return 'products/'.rawurlencode($product->external_id).'/variations/'.(int) $variant;
    }

    public function writePrice(Integration $integration, Product $product, string $price): void
    {
        $this->request($integration, 'put', 'products/'.rawurlencode($product->external_id), ['regular_price' => $price]);
    }

    public function registerWebhooks(Integration $integration, string $url): void
    {
        $existing = collect($this->request($integration, 'get', 'webhooks', ['per_page' => 100])->json())
            ->where('delivery_url', $url)->pluck('topic')->all();
        foreach (array_diff(['product.created', 'product.updated', 'order.created', 'order.updated'], $existing) as $topic) {
            $this->request($integration, 'post', 'webhooks', [
                'name' => 'CommercePilot '.$topic, 'topic' => $topic, 'delivery_url' => $url,
                'secret' => $integration->credentials['webhook_secret'],
            ]);
        }
    }

    public function verifyWebhook(Integration $integration, Request $request): ?array
    {
        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $integration->credentials['webhook_secret'] ?? '', true));
        if (empty($integration->credentials['webhook_secret']) || ! hash_equals($expected, (string) $request->header('X-WC-Webhook-Signature'))) {
            return null;
        }

        return [(string) $request->header('X-WC-Webhook-Delivery-ID'), (string) $request->header('X-WC-Webhook-Topic')];
    }

    public function parseWebhook(string $topic, array $payload): ?array
    {
        return match (true) {
            in_array($topic, ['product.created', 'product.updated'], true) => ['resource' => 'products', 'item' => $this->product($payload)],
            in_array($topic, ['order.created', 'order.updated'], true) => ['resource' => 'orders', 'item' => $this->order($payload)],
            default => null,
        };
    }

    public function revoke(Integration $integration): void
    {
        // REST keys can only be revoked by the merchant in WooCommerce settings; we erase our copy.
    }

    private function paginate(Integration $integration, string $path, ?string $cursor, ?CarbonInterface $since, callable $map): Page
    {
        $page = max(1, (int) $cursor);
        $query = ['per_page' => self::PER_PAGE, 'page' => $page, 'orderby' => 'id', 'order' => 'asc'];
        if ($since) {
            $query += ['modified_after' => $since->copy()->utc()->format('Y-m-d\TH:i:s'), 'dates_are_gmt' => 'true'];
        }
        $rows = $this->request($integration, 'get', $path, $query)->json();

        return new Page(array_map($map, $rows), count($rows) === self::PER_PAGE ? (string) ($page + 1) : null);
    }

    private function request(Integration $integration, string $method, string $path, array $data = []): Response
    {
        $url = rtrim((string) $integration->store->domain, '/').'/wp-json/wc/v3/'.$path;
        try {
            $response = SafeHttp::client($url, httpsOnly: true)
                ->withBasicAuth($integration->credentials['consumer_key'], $integration->credentials['consumer_secret'])
                ->acceptJson()->{$method}($url, $data);
        } catch (ConnectionException) {
            throw new ConnectorException('WooCommerce did not respond.', 'retryable');
        } catch (UserError $e) {
            throw new ConnectorException($e->getMessage(), 'retryable'); // For example, the address cannot be found for a moment.
        }
        if (! $response->successful()) {
            throw ConnectorException::fromResponse('WooCommerce', $response);
        }
        if (! is_array($response->json())) {
            throw new ConnectorException('That address did not answer like a WooCommerce store.', 'validation');
        }

        return $response;
    }

    private function product(array $p): array
    {
        return [
            'external_id' => (string) $p['id'],
            'sku' => ($p['sku'] ?? '') ?: null,
            'title' => ($p['name'] ?? '') ?: 'Untitled',
            'description' => trim(html_entity_decode(strip_tags(($p['description'] ?? '') ?: ($p['short_description'] ?? '')))),
            'price' => is_numeric($p['price'] ?? null) ? $p['price'] : null,
            'stock' => isset($p['stock_quantity']) ? (int) $p['stock_quantity'] : null,
            'status' => ($p['status'] ?? '') === 'publish' ? 'active' : 'draft',
            'url' => $p['permalink'] ?? null,
            'images' => array_values(array_filter(array_column($p['images'] ?? [], 'src'))),
            'collections' => array_values(array_filter(array_map(fn ($c) => html_entity_decode($c['name'] ?? ''), $p['categories'] ?? []), fn ($n) => $n !== '' && $n !== 'Uncategorized')),
            'variants' => count($p['variations'] ?? []),
            'specs' => array_map(fn ($a) => ['name' => $a['name'] ?? '', 'value' => implode(', ', $a['options'] ?? [])], $p['attributes'] ?? []),
        ];
    }

    /** WooCommerce lists only the numbers of a product's variants, so each such product needs one more request. */
    private function options(Integration $integration, array $p): array
    {
        if (empty($p['variations'])) {
            return ['options' => null];
        }
        $rows = $this->request($integration, 'get', 'products/'.(int) $p['id'].'/variations', ['per_page' => 100])->json();
        $options = array_map(fn ($v) => [
            'id' => (string) $v['id'],
            'title' => implode(' / ', array_filter(array_column($v['attributes'] ?? [], 'option'))) ?: "Variant {$v['id']}",
            'sku' => ($v['sku'] ?? '') ?: null, 'price' => is_numeric($v['price'] ?? null) ? $v['price'] : null, 'stock' => $v['stock_quantity'] ?? null,
        ], $rows);
        $counted = array_filter(array_column($options, 'stock'), fn ($n) => $n !== null);

        // Stock is often kept per variant only. Their sum lets the low stock warning work for these products too.
        return ['options' => $options] + (! isset($p['stock_quantity']) && $counted ? ['stock' => (int) array_sum($counted)] : []);
    }

    /** Only the country is kept. Buyer names, addresses and e-mails are deliberately not. */
    private function order(array $o): array
    {
        return [
            'external_id' => (string) $o['id'],
            'total' => $o['total'] ?? 0,
            'discount' => $o['discount_total'] ?? null,
            'currency' => $o['currency'] ?? 'INR',
            'status' => $o['status'] ?? 'unknown',
            'placed_at' => isset($o['date_created_gmt']) ? $o['date_created_gmt'].'Z' : null,
            // A shop marks an order as completed when it leaves.
            'sent_at' => ($o['status'] ?? '') === 'completed' && ! empty($o['date_completed_gmt']) ? $o['date_completed_gmt'].'Z' : null,
            'email' => $o['billing']['email'] ?? null,
            'country' => ($o['shipping']['country'] ?? '') ?: ($o['billing']['country'] ?? null),
            'lines' => array_map(fn ($l) => ['product_ref' => empty($l['product_id']) ? null : (string) $l['product_id'], 'title' => ($l['parent_name'] ?? null) ?: ($l['name'] ?? 'Product'), 'quantity' => (int) ($l['quantity'] ?? 1), 'total' => $l['total'] ?? 0], $o['line_items'] ?? []),
        ];
    }
}
