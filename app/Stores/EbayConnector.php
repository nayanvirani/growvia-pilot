<?php

namespace App\Stores;

use App\Models\Integration;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * eBay. Listings come from the older XML interface, because the newer one only knows listings that were made with it.
 * Orders come from the newer one.
 */
class EbayConnector implements Connector, PriceWriter
{
    use ApiCalls;

    private const API = 'https://api.ebay.com';

    private const SCOPES = 'https://api.ebay.com/oauth/api_scope https://api.ebay.com/oauth/api_scope/sell.inventory https://api.ebay.com/oauth/api_scope/sell.fulfillment.readonly';

    private const VERSION = '1489';

    /** A change goes to the eBay website where the product is listed. */
    private const SITES = ['GBP' => 3, 'EUR' => 77, 'AUD' => 15, 'CAD' => 2];

    private const SIZE = 100;

    public function capabilities(): array
    {
        return ['product_read', 'product_write', 'order_read'];
    }

    public function authorizeUrl(string $state, string $redirect, string $verifier): string
    {
        return 'https://auth.ebay.com/oauth2/authorize?'.http_build_query(['client_id' => config('growvia.ebay.client_id'), 'redirect_uri' => config('growvia.ebay.ru_name'), 'response_type' => 'code', 'scope' => self::SCOPES, 'state' => $state], encoding_type: PHP_QUERY_RFC3986);
    }

    /** @return array{name: string, domain: string, currency: string, integration: array} */
    public function connect(string $code, string $redirect, string $verifier): array
    {
        $integration = $this->signIn(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('growvia.ebay.ru_name')]);
        $name = (string) $this->xml(new Integration($integration), 'GetUser')->User->UserID;
        if ($name === '') {
            throw new ConnectorException('eBay did not say which account this is. Start again.', 'validation');
        }

        return ['name' => $name, 'domain' => 'ebay.com/usr/'.$name, 'currency' => 'USD', 'integration' => $integration];
    }

    public function testConnection(Integration $integration): array
    {
        return ['name' => (string) $this->xml($integration, 'GetUser')->User->UserID];
    }

    /** Every open listing ends within the next 120 days or is renewed each month, so this finds all of them. */
    public function fetchProducts(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['page' => 1, 'from' => now()->toIso8601ZuluString()];
        $x = $this->xml($integration, 'GetSellerList', '<DetailLevel>ReturnAll</DetailLevel><IncludeVariations>true</IncludeVariations><EndTimeFrom>'.$at['from'].'</EndTimeFrom><EndTimeTo>'.CarbonImmutable::parse($at['from'])->addDays(119)->toIso8601ZuluString().'</EndTimeTo>'
            .'<Pagination><EntriesPerPage>'.self::SIZE.'</EntriesPerPage><PageNumber>'.$at['page'].'</PageNumber></Pagination>');
        $items = [];
        foreach ($x->ItemArray->Item ?? [] as $i) {
            if (in_array((string) $i->SellingStatus->ListingStatus, ['', 'Active'], true)) {
                $items[] = $this->product($i);
            }
        }

        return new Page($items, (string) $x->HasMoreItems === 'true' ? json_encode(['page' => $at['page'] + 1] + $at) : null);
    }

    private function product(SimpleXMLElement $i): array
    {
        $left = fn (SimpleXMLElement $x) => max(0, (int) $x->Quantity - (int) $x->SellingStatus->QuantitySold);
        $variants = [];
        foreach ($i->Variations->Variation ?? [] as $v) {
            $names = [];
            foreach ($v->VariationSpecifics->NameValueList ?? [] as $n) {
                $names[] = (string) $n->Value;
            }
            $variants[] = ['title' => implode(' / ', $names), 'sku' => (string) $v->SKU ?: null, 'price' => (string) $v->StartPrice, 'stock' => $left($v)];
        }
        $specs = [];
        foreach ($i->ItemSpecifics->NameValueList ?? [] as $n) {
            $specs[] = ['name' => (string) $n->Name, 'value' => implode(', ', array_map(strval(...), iterator_to_array($n->Value, false)))];
        }
        $price = $i->SellingStatus->CurrentPrice;
        $pictures = [];
        foreach ($i->PictureDetails->PictureURL ?? [] as $u) {
            $pictures[] = (string) $u;
        }

        return [
            'external_id' => (string) $i->ItemID, 'sku' => (string) $i->SKU ?: null, 'title' => (string) $i->Title, 'description' => Stores::plain((string) $i->Description), 'price' => (string) $price, 'currency' => (string) ($price['currencyID'] ?? 'USD'),
            'stock' => $variants ? array_sum(array_column($variants, 'stock')) : $left($i), 'status' => 'active', 'url' => (string) $i->ListingDetails->ViewItemURL ?: null, 'images' => $pictures, 'specs' => array_slice($specs, 0, 30),
            'variants' => count($variants), 'options' => $variants ? array_slice($variants, 0, 100) : null,
        ];
    }

    public function fetchOrders(Integration $integration, ?string $cursor, ?CarbonInterface $since): Page
    {
        $at = $cursor ? json_decode($cursor, true) : ['filter' => $since ? 'lastmodifieddate:['.$since->format('Y-m-d\TH:i:s.v\Z').'..]' : 'creationdate:['.now()->subYear()->format('Y-m-d\TH:i:s.v\Z').'..]', 'offset' => 0];
        $json = $this->call('eBay', fn ($http) => $http->withToken($this->fresh($integration))->get(self::API.'/sell/fulfillment/v1/order', $at + ['limit' => self::SIZE]));
        $next = $at['offset'] + self::SIZE;

        // Only amounts, the country and what was sold are kept. The name and address of the buyer are ignored.
        return new Page(array_map(function ($o) {
            $total = $o['pricingSummary']['total'] ?? [];
            $fee = $o['totalMarketplaceFee'] ?? null;

            return [
                'external_id' => (string) $o['orderId'], 'total' => $total['value'] ?? 0, 'discount' => abs((float) ($o['pricingSummary']['priceDiscount']['value'] ?? 0)), 'currency' => $total['currency'] ?? 'USD', 'placed_at' => $o['creationDate'],
                'status' => match (true) {
                    ($o['cancelStatus']['cancelState'] ?? '') === 'CANCELED' => 'cancelled',
                    ($o['orderPaymentStatus'] ?? '') === 'FULLY_REFUNDED' => 'refunded',
                    default => mb_strtolower($o['orderFulfillmentStatus'] ?? 'paid'),
                },
                'country' => $o['fulfillmentStartInstructions'][0]['shippingStep']['shipTo']['contactAddress']['countryCode'] ?? null,
                'lines' => array_map(fn ($l) => ['product_ref' => $l['legacyItemId'] ?? null, 'title' => $l['title'] ?? 'Listing', 'quantity' => (int) ($l['quantity'] ?? 1), 'total' => $l['lineItemCost']['value'] ?? 0], $o['lineItems'] ?? []),
            ] + ($fee && ($fee['currency'] ?? '') === ($total['currency'] ?? '') ? ['fee' => $fee['value']] : []);
        }, $json['orders'] ?? []), $next < ($json['total'] ?? 0) && ! empty($json['orders']) ? json_encode(['offset' => $next] + $at) : null);
    }

    public function publishProduct(Integration $integration, Product $product, array $changes): void
    {
        if (mb_strlen($changes['title'] ?? '') > 80) {
            throw new ConnectorException('eBay titles can have at most 80 characters. Shorten the title and send it for approval again.', 'validation');
        }
        $this->revise($integration, $product, array_filter(['Title' => $changes['title'] ?? null, 'Description' => isset($changes['description']) ? nl2br(e($changes['description'])) : null]));
    }

    public function readListing(Integration $integration, Product $product): ?array
    {
        $i = $this->item($integration, $product);

        return ['title' => (string) $i->Title, 'description' => (string) $i->Description];
    }

    public function restoreListing(Integration $integration, Product $product, array $listing): void
    {
        $this->revise($integration, $product, array_filter(['Title' => $listing['title'], 'Description' => $listing['description']]));
    }

    public function readPrice(Integration $integration, Product $product): float
    {
        return (float) $this->item($integration, $product)->SellingStatus->CurrentPrice;
    }

    public function writePrice(Integration $integration, Product $product, string $price): void
    {
        $this->revise($integration, $product, ['StartPrice' => $price]);
    }

    private function item(Integration $integration, Product $product): SimpleXMLElement
    {
        return $this->xml($integration, 'GetItem', '<DetailLevel>ReturnAll</DetailLevel><ItemID>'.(int) $product->external_id.'</ItemID>')->Item;
    }

    private function revise(Integration $integration, Product $product, array $fields): void
    {
        $xml = '<Item><ItemID>'.(int) $product->external_id.'</ItemID>';
        foreach ($fields as $name => $value) {
            $xml .= "<{$name}>".htmlspecialchars($value, ENT_XML1 | ENT_SUBSTITUTE).($name === 'Description' ? '</Description><DescriptionReviseMode>Replace</DescriptionReviseMode>' : "</{$name}>");
        }
        $this->xml($integration, 'ReviseFixedPriceItem', $xml.'</Item>', self::SITES[$product->currency] ?? 0);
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

    public function revoke(Integration $integration): void {} // Erasing the tokens is enough; the seller can also remove the app on eBay.

    private function signIn(array $form): array
    {
        return $this->tokens($this->call('eBay', fn ($http) => $http->withBasicAuth(config('growvia.ebay.client_id'), config('growvia.ebay.client_secret'))->asForm()->post(self::API.'/identity/v1/oauth2/token', $form)));
    }

    private function fresh(Integration $integration): string
    {
        return $this->token($integration, fn ($refresh) => $this->signIn(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'scope' => self::SCOPES]));
    }

    private function xml(Integration $integration, string $call, string $body = '', int $site = 0): SimpleXMLElement
    {
        $token = $this->fresh($integration);
        try {
            $response = Http::timeout(60)->connectTimeout(8)->withoutRedirecting()->withHeaders(['X-EBAY-API-IAF-TOKEN' => $token, 'X-EBAY-API-CALL-NAME' => $call, 'X-EBAY-API-SITEID' => (string) $site, 'X-EBAY-API-COMPATIBILITY-LEVEL' => self::VERSION])
                ->withBody("<?xml version=\"1.0\" encoding=\"utf-8\"?><{$call}Request xmlns=\"urn:ebay:apis:eBLBaseComponents\">{$body}</{$call}Request>", 'text/xml')->post(self::API.'/ws/api.dll');
        } catch (ConnectionException) {
            throw new ConnectorException('eBay did not respond.', 'retryable');
        }
        if (! $response->successful()) {
            throw ConnectorException::fromResponse('eBay', $response);
        }
        // Without its name the elements can be read directly. The network stays closed for anything the answer refers to.
        $x = simplexml_load_string(str_replace('xmlns="urn:ebay:apis:eBLBaseComponents"', '', $response->body()), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (! $x) {
            throw new ConnectorException('eBay sent an answer that cannot be read.', 'retryable');
        }
        if ((string) $x->Ack === 'Failure') {
            $codes = $texts = [];
            foreach ($x->Errors as $e) {
                $codes[] = (string) $e->ErrorCode;
                $texts[] = (string) ($e->LongMessage ?: $e->ShortMessage);
            }
            throw match (true) {
                (bool) array_intersect($codes, ['931', '932', '16110', '17470', '21916984', '21917053']) => new ConnectorException('eBay no longer accepts the connection. Connect it again.', 'revoked'),
                in_array('518', $codes, true) => new ConnectorException('eBay asks us to slow down.', 'rate_limit', 900),
                default => new ConnectorException('eBay refused the request. '.mb_substr(implode(' ', $texts), 0, 400), 'validation'),
            };
        }

        return $x;
    }
}
