<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/** Amazon India through the Selling Partner API. Listings are known by the seller's own code (SKU). */
class AmazonConnector implements Connector, PriceWriter
{
    use ApiCalls;

    private const BASE = 'https://sellingpartnerapi-eu.amazon.com'; // Amazon serves India from here.

    private const TOKEN = 'https://api.amazon.com/auth/o2/token';

    private const MARKET = 'A21TJRUUN4KGV';

    private const LANGUAGE = 'en_IN';

    /** One search shows at most 1,000 listings. After that it goes on from the date of the last one. */
    private const PAGES = 50;

    /** Our field => attribute at Amazon. */
    private const TEXTS = ['title' => 'item_name', 'description' => 'product_description', 'points' => 'bullet_point', 'search_words' => 'generic_keyword'];

    public function capabilities(): array
    {
        return ['product_read', 'product_write', 'order_read'];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier): string
    {
        return 'https://sellercentral.amazon.in/apps/authorize/consent?'.http_build_query(['application_id' => config('growvia.amazon.app_id'), 'state' => $state] + (config('growvia.amazon.draft') ? ['version' => 'beta'] : []));
    }

    /** @return array{name: string, domain: string, currency: string, integration: array} */
    public function connect(string $code, string $redirect, string $verifier, string $seller = ''): array
    {
        if (! preg_match('/^[A-Z0-9]{8,30}$/D', $seller)) {
            throw new ConnectorException('Amazon did not say which seller account this is. Start again.', 'validation');
        }
        $integration = $this->tokens($this->call('Amazon', fn ($http) => $http->asForm()->post(self::TOKEN, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect] + $this->keys())));
        $integration['credentials']['seller'] = $seller;
        // The number came with the address, so it counts only when Amazon opens that seller's listings with this sign-in.
        $this->testConnection(new Integration($integration));

        return ['name' => 'Amazon India', 'domain' => "amazon.in/sp?seller={$seller}", 'currency' => 'INR', 'integration' => $integration];
    }

    public function testConnection(Integration $integration): array
    {
        return $this->listings($integration, ['pageSize' => 1]);
    }

    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['from' => $since?->toIso8601ZuluString(), 'token' => null, 'page' => 1];
        $date = $since ? 'lastUpdated' : 'created';
        $json = $this->listings($integration, array_filter(['includedData' => 'summaries,attributes,offers,fulfillmentAvailability', 'sortBy' => "{$date}Date", 'sortOrder' => 'ASC', 'pageSize' => 20, "{$date}After" => $at['from'], 'pageToken' => $at['token']]));
        $items = $json['items'] ?? [];
        $next = $json['pagination']['nextToken'] ?? null;
        $last = end($items)['summaries'][0]["{$date}Date"] ?? null;
        $cursor = match (true) {
            $next && $at['page'] < self::PAGES => ['token' => $next, 'page' => $at['page'] + 1] + $at,
            $at['page'] >= self::PAGES && $last && $last !== $at['from'] => ['from' => $last, 'token' => null, 'page' => 1],
            default => null,
        };

        return new Page(array_values(array_filter(array_map($this->product(...), $items))), $cursor ? json_encode($cursor) : null);
    }

    private function product(array $item): ?array
    {
        $s = $this->here($item['summaries'] ?? []);
        $a = $item['attributes'] ?? [];
        $title = $s['itemName'] ?? $this->text($a, 'title');
        if (! $title) {
            return null; // An unfinished listing that nobody can see.
        }
        $offer = array_find($item['offers'] ?? [], fn ($o) => ($o['marketplaceId'] ?? '') === self::MARKET && ($o['offerType'] ?? '') === 'B2C');
        $stock = array_filter(array_column($item['fulfillmentAvailability'] ?? [], 'quantity'), is_int(...));
        $pictures = array_map(fn ($n) => $a["other_product_image_locator_{$n}"][0]['media_location'] ?? null, range(1, 8));
        $facts = array_map(fn ($name, $key) => ['name' => $name, 'value' => $this->here($a[$key] ?? [])['value'] ?? null], ['Brand', 'Color', 'Size', 'Material', 'Style'], ['brand', 'color', 'size', 'material', 'style']);
        $points = array_map(fn ($p) => ['name' => 'Point', 'value' => $p], explode("\n", $this->text($a, 'points')));

        return [
            'external_id' => (string) $item['sku'], 'sku' => (string) $item['sku'], 'title' => $title, 'description' => Stores::plain($this->text($a, 'description')),
            'price' => $offer['price']['amount'] ?? null, 'currency' => $offer['price']['currencyCode'] ?? 'INR', 'stock' => $stock ? array_sum($stock) : null,
            'status' => in_array('BUYABLE', $s['status'] ?? [], true) ? 'active' : 'draft', 'url' => empty($s['asin']) ? null : "https://www.amazon.in/dp/{$s['asin']}",
            'images' => array_values(array_filter([$s['mainImage']['link'] ?? null, ...$pictures])),
            'specs' => array_values(array_filter([...$facts, ...$points], fn ($f) => is_scalar($f['value']) && (string) $f['value'] !== '')),
        ];
    }

    /** Amazon gives the order, never who bought it: names and addresses are not asked for. */
    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['from' => ($since ?? CarbonImmutable::now()->subDays(90))->toIso8601ZuluString(), 'token' => null];
        try {
            $json = $this->api($integration, 'get', '/orders/2026-01-01/orders', array_filter(['marketplaceIds' => self::MARKET, 'lastUpdatedAfter' => $at['from'], 'maxResultsPerPage' => 100, 'includedData' => 'PROCEEDS', 'paginationToken' => $at['token']]));
        } catch (ConnectorException $e) {
            throw $e->type === 'rate_limit' ? new ConnectorException($e->getMessage(), 'rate_limit', 200) : $e; // Amazon gives one page every three minutes once the first 20 are used.
        }
        $next = $json['pagination']['nextToken'] ?? null;

        return new Page(array_values(array_filter(array_map($this->order(...), $json['orders'] ?? []))), $next ? json_encode(['token' => $next] + $at) : null);
    }

    private function order(array $o): ?array
    {
        $status = $o['fulfillment']['fulfillmentStatus'] ?? 'UNSHIPPED';
        $total = $o['proceeds']['grandTotal'] ?? null;
        if (! $total && $status !== 'CANCELLED') {
            return null; // The payment is not confirmed yet. It comes again when it is.
        }

        return [
            'external_id' => (string) $o['orderId'], 'total' => $total['amount'] ?? 0, 'currency' => $total['currencyCode'] ?? 'INR', 'status' => mb_strtolower($status), 'placed_at' => $o['createdTime'],
            'lines' => array_map(fn ($i) => ['product_ref' => $i['product']['sellerSku'] ?? null, 'title' => $i['product']['title'] ?? 'Product', 'quantity' => (int) ($i['quantityOrdered'] ?? 0), 'total' => $i['proceeds']['proceedsTotal']['amount'] ?? (float) ($i['product']['price']['unitPrice']['amount'] ?? 0) * (int) ($i['quantityOrdered'] ?? 0)], $o['orderItems'] ?? []),
        ];
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        $texts = array_intersect_key($changes, self::TEXTS);
        if (mb_strlen($texts['title'] ?? '') > 200) {
            throw new ConnectorException('Amazon titles can have at most 200 characters. Shorten the title and send it for approval again.', 'validation');
        }
        if (isset($texts['description'])) {
            $texts['description'] = str_replace("\n", '<br>', $texts['description']);
        }
        $this->write($integration, $product, $texts);
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        $a = $this->listing($integration, $product)['attributes'] ?? [];

        return array_map(fn ($field) => $this->text($a, $field), array_combine(array_keys(self::TEXTS), array_keys(self::TEXTS)));
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->write($integration, $product, array_intersect_key($listing, self::TEXTS));
    }

    public function readPrice(Integration $integration, Product $product): float
    {
        $offer = array_find($this->listing($integration, $product, 'offers')['offers'] ?? [], fn ($o) => ($o['marketplaceId'] ?? '') === self::MARKET && ($o['offerType'] ?? '') === 'B2C');

        return (float) ($offer['price']['amount'] ?? throw new ConnectorException('Amazon shows no price for this product.', 'validation'));
    }

    public function writePrice(Integration $integration, Product $product, string $price): void
    {
        $item = $this->listing($integration, $product);
        $offers = $item['attributes']['purchasable_offer'] ?? [];
        $ours = array_find_key($offers, fn ($o) => ($o['marketplace_id'] ?? '') === self::MARKET && ($o['audience'] ?? 'ALL') === 'ALL');
        if ($ours === null) {
            throw new ConnectorException('Amazon shows no price for this product.', 'validation');
        }
        $offers[$ours]['our_price'] = [['schedule' => [['value_with_tax' => (float) $price]]]];
        $this->patch($integration, $product, $item, [['op' => 'replace', 'path' => '/attributes/purchasable_offer', 'value' => $offers]]);
    }

    /** Replaces our language only. Texts in Hindi and other languages stay. */
    private function write(Integration $integration, Product $product, array $texts): void
    {
        $item = $this->listing($integration, $product);
        $patches = [];
        foreach ($texts as $field => $text) {
            $name = self::TEXTS[$field];
            $others = array_values(array_filter($item['attributes'][$name] ?? [], fn ($v) => ! $this->ours($v)));
            $new = array_map(fn ($line) => ['value' => $line, 'language_tag' => self::LANGUAGE, 'marketplace_id' => self::MARKET], array_values(array_filter($field === 'points' ? explode("\n", $text) : [$text], fn ($l) => trim($l) !== '')));
            if ($new || $others) {
                $patches[] = ['op' => 'replace', 'path' => "/attributes/{$name}", 'value' => [...$new, ...$others]];
            } elseif (! empty($item['attributes'][$name])) {
                $patches[] = ['op' => 'delete', 'path' => "/attributes/{$name}", 'value' => [['language_tag' => self::LANGUAGE, 'marketplace_id' => self::MARKET]]];
            }
        }
        $patches && $this->patch($integration, $product, $item, $patches);
    }

    private function patch(Integration $integration, Product $product, array $item, array $patches): void
    {
        $kind = $this->here($item['summaries'] ?? [])['productType'] ?? throw new ConnectorException('Amazon does not say what kind of product this is, so it cannot be changed from here.', 'validation');
        $answer = $this->api($integration, 'patch', $this->path($integration, $product), ['productType' => $kind, 'patches' => $patches], ['marketplaceIds' => self::MARKET]);
        if (($answer['status'] ?? '') !== 'ACCEPTED') {
            $why = implode(' ', array_column(array_filter($answer['issues'] ?? [], fn ($i) => ($i['severity'] ?? '') === 'ERROR'), 'message'));
            throw new ConnectorException(trim('Amazon did not accept the change. '.mb_substr($why, 0, 400)), 'validation');
        }
    }

    private function text(array $attributes, string $field): string
    {
        $values = array_column(array_filter($attributes[self::TEXTS[$field]] ?? [], $this->ours(...)), 'value');

        return $field === 'points' ? implode("\n", $values) : (string) ($values[0] ?? '');
    }

    private function ours(array $value): bool
    {
        return ($value['marketplace_id'] ?? self::MARKET) === self::MARKET && ($value['language_tag'] ?? self::LANGUAGE) === self::LANGUAGE;
    }

    private function here(array $rows): array
    {
        return array_find($rows, fn ($r) => ($r['marketplaceId'] ?? $r['marketplace_id'] ?? self::MARKET) === self::MARKET) ?? [];
    }

    private function listing(Integration $integration, Product $product, string $parts = 'summaries,attributes'): array
    {
        return $this->api($integration, 'get', $this->path($integration, $product), ['marketplaceIds' => self::MARKET, 'includedData' => $parts]);
    }

    private function listings(Integration $integration, array $query): array
    {
        return $this->api($integration, 'get', "/listings/2021-08-01/items/{$integration->credentials['seller']}", ['marketplaceIds' => self::MARKET] + $query);
    }

    private function path(Integration $integration, Product $product): string
    {
        return "/listings/2021-08-01/items/{$integration->credentials['seller']}/".rawurlencode($product->external_id);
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

    public function revoke(Integration $integration): void {} // Erasing the tokens is enough; the seller can also remove the app in Seller Central.

    private function keys(): array
    {
        return ['client_id' => config('growvia.amazon.client_id'), 'client_secret' => config('growvia.amazon.client_secret')];
    }

    private function api(Integration $integration, string $method, string $path, array $data = [], array $query = []): array
    {
        $token = $this->token($integration, fn ($refresh) => $this->tokens($this->call('Amazon', fn ($http) => $http->asForm()->post(self::TOKEN, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh] + $this->keys()))));

        return $this->call('Amazon', fn ($http) => $http->withHeaders(['x-amz-access-token' => $token])->withUserAgent('CommerceApp/1.0 (Language=PHP)')->{$method}(self::BASE.$path.($query ? '?'.http_build_query($query) : ''), $data));
    }
}
