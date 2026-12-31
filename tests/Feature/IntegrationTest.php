<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Models\Integration;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\WebhookEvent;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Stores\Stores;
use App\Support\SafeHttp;
use App\Support\UserError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function wooProduct(int $id, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => "Product {$id}", 'sku' => "S{$id}", 'price' => '10.00', 'description' => '<p>Soft &amp; warm</p>', 'status' => 'publish', 'stock_quantity' => 20, 'images' => [], 'attributes' => []];
    }

    private function woo($tenant): Store
    {
        return $this->inTenant($tenant, fn () => app(Stores::class)->connect('woocommerce', 'Shop', 'https://shop.example', ['credentials' => ['consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1', 'webhook_secret' => 'whsec']]));
    }

    public function test_woocommerce_connects_syncs_all_pages_and_encrypts_keys(): void
    {
        [$user, $tenant] = $this->workspace();
        Http::fake(function ($request) {
            $page = (int) ($request['page'] ?? 1);
            if (str_contains($request->url(), '/orders')) {
                return Http::response([['id' => 5, 'total' => '99.50', 'currency' => 'INR', 'status' => 'completed', 'date_created_gmt' => '2026-12-01T10:00:00', 'billing' => ['email' => 'buyer@example.com']]]);
            }

            return Http::response($page === 1 ? array_map(fn ($i) => $this->wooProduct($i), range(1, 50)) : [$this->wooProduct(51)]);
        });
        $this->as($user, $tenant)->postJson('/api/connect/woocommerce', ['name' => 'Shop', 'url' => 'https://shop.example', 'consumer_key' => 'ck_live', 'consumer_secret' => 'cs_live', 'currency' => 'INR'])
            ->assertCreated()->assertJsonMissing(['consumer_key' => 'ck_live']);
        $this->inTenant($tenant, function () {
            $this->assertSame(51, Product::count());
            $this->assertSame('Soft & warm', Product::first()->description);
            $this->assertSame(1, Order::count());
            $this->assertSame(['succeeded'], SyncRun::pluck('status')->unique()->all());
        });
        $this->assertStringNotContainsString('ck_live', DB::table('integrations')->value('credentials'));
    }

    public function test_wrong_keys_do_not_create_a_store(): void
    {
        [$user, $tenant] = $this->workspace();
        Http::fake(['*' => Http::response([], 401)]);
        $this->as($user, $tenant)->postJson('/api/connect/woocommerce', ['name' => 'Shop', 'url' => 'https://shop.example', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x', 'currency' => 'INR'])->assertUnprocessable();
        $this->assertSame(0, $this->inTenant($tenant, fn () => Store::count()));
    }

    public function test_failed_sync_is_visible_and_next_sync_is_incremental(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        $sync = fn () => $this->inTenant($tenant, fn () => app(Stores::class)->sync($store->fresh()));
        Http::fakeSequence()->push([$this->wooProduct(1)])->push([])->push([], 403)->push([])->push([])->push([]);
        $sync();
        $sync();
        $this->inTenant($tenant, function () {
            $failed = SyncRun::where('status', 'failed')->sole();
            $this->assertSame('permission', $failed->error_type);
        });
        $sync();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'modified_after'));
    }

    public function test_revoked_connection_asks_for_reconnect(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        Http::fake(['*' => Http::response([], 401)]);
        $this->inTenant($tenant, function () use ($store) {
            app(Stores::class)->sync($store);
            $this->assertSame('needs_reconnect', $store->fresh()->status);
            $this->assertSame('revoked', $store->integration->fresh()->health);
        });
    }

    public function test_webhook_needs_valid_signature_and_ignores_replays(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        $this->inTenant($tenant, fn () => Workflow::create(['name' => 'W', 'trigger' => 'product.created', 'status' => 'active', 'steps' => [['type' => 'action', 'action' => 'create_task', 'text' => 'Check {title}']]]));
        $body = json_encode($this->wooProduct(7));
        $send = fn (string $secret) => $this->call('POST', "/webhooks/woocommerce/{$store->integration->uuid}", server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, $secret, true)), 'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => 'd1', 'HTTP_X_WC_WEBHOOK_TOPIC' => 'product.created',
        ], content: $body);
        $send('wrong')->assertUnauthorized();
        $send('whsec')->assertOk();
        $send('whsec')->assertOk();
        $this->inTenant($tenant, function () {
            $this->assertSame(1, Product::count());
            $this->assertSame(1, WebhookEvent::count());
            $this->assertNull(WebhookEvent::first()->payload);
            $this->assertSame('succeeded', WorkflowRun::sole()->status);
        });
    }

    public function test_disconnect_erases_credentials_but_keeps_products(): void
    {
        [$user, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        $this->inTenant($tenant, fn () => Product::create(['store_id' => $store->id, 'external_id' => '1', 'title' => 'Keep']));
        $this->as($user, $tenant)->deleteJson("/api/connect/stores/{$store->id}")->assertNoContent();
        $this->assertSame(0, DB::table('integrations')->count());
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_private_addresses_are_blocked(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '192.168.1.1', '100.64.0.1', '::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::'] as $ip) {
            SafeHttp::$resolver = fn () => [$ip];
            try {
                SafeHttp::client('https://evil.example');
                $this->fail("{$ip} was allowed");
            } catch (UserError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_small_answer_cannot_unpack_into_a_huge_one(): void
    {
        $gzip = fn (string $html) => Http::response(gzencode($html, 9), 200, ['Content-Encoding' => 'gzip']);
        Http::fake(['ok.example*' => $gzip('<title>Table linen</title>'), 'bomb.example*' => $gzip(str_repeat(' ', 5_000_000))]);
        $this->assertSame('Table linen', SafeHttp::page('https://ok.example')['title']);
        $this->expectExceptionMessage('too large');
        SafeHttp::page('https://bomb.example');
    }

    public function test_only_web_addresses_are_kept_as_product_links(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        $this->inTenant($tenant, function () use ($store) {
            app(Catalog::class)->saveProducts($store, [
                ['external_id' => '1', 'title' => 'Bad', 'url' => 'javascript:alert(1)', 'images' => ['data:text/html,x', 'https://img.example/a b.jpg']],
                ['external_id' => '2', 'title' => 'Good', 'url' => 'https://shop.example/p?id=2'],
            ]);
            $bad = Product::where('external_id', '1')->first();
            $this->assertNull($bad->url);
            $this->assertSame(['https://img.example/a%20b.jpg'], $bad->images);
            $this->assertSame('https://shop.example/p?id=2', Product::where('external_id', '2')->value('url'));
        });
    }

    public function test_a_failed_sign_in_never_shows_a_text_from_the_address(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->as($user, $tenant)->get('/integrations/meta/callback?state=x&error=Call+us')->assertRedirect('/connect/meta?error=1');
        $this->as($user, $tenant)->getJson('/api/connect')->assertJsonPath('problem.text', 'The sign-in could not be verified. Start again.');
        $this->travel(11)->minutes();
        $this->as($user, $tenant)->getJson('/api/connect')->assertJsonPath('problem', null);
    }

    public function test_redirect_to_private_address_is_blocked(): void
    {
        SafeHttp::$resolver = fn ($host) => $host === 'ok.example' ? ['93.184.216.34'] : ['127.0.0.1'];
        Http::fake(['ok.example*' => Http::response('', 302, ['Location' => 'http://internal.example/admin'])]);
        $this->expectException(UserError::class);
        SafeHttp::page('https://ok.example');
    }

    public function test_csv_import_reports_bad_rows_and_export_neutralises_formulas(): void
    {
        [$user, $tenant] = $this->workspace();
        $csv = "title,sku,price,stock,images\n=cmd|calc,A1,\"1,200\",3,https://img.example/1.jpg\n,A2,5,1,\nBad price,A3,abc,1,\n";
        $this->as($user, $tenant)->post('/api/connect/csv', ['file' => UploadedFile::fake()->createWithContent('p.csv', $csv), 'name' => 'Etsy export', 'currency' => 'INR'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('saved', 1)->assertJsonCount(2, 'problems');
        $out = $this->as($user, $tenant)->get('/api/products/export')->streamedContent();
        $this->assertStringContainsString("'=cmd|calc", $out);
        $this->assertStringContainsString('1200.00', $out);
    }

    public function test_shopify_callback_needs_matching_state_and_hmac(): void
    {
        config(['growvia.shopify.client_id' => 'id', 'growvia.shopify.client_secret' => 'sec']);
        [$user, $tenant] = $this->workspace();
        $url = $this->as($user, $tenant)->postJson('/api/connect/shopify/start', ['shop' => 'demo'])->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $params = ['code' => 'c', 'shop' => 'demo.myshopify.com', 'state' => $q['state'], 'timestamp' => '1'];
        ksort($params);
        $signed = $params + ['hmac' => hash_hmac('sha256', urldecode(http_build_query($params)), 'sec')];
        Http::fake([
            '*/oauth/access_token' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 3600, 'scope' => 'read_products']),
            '*/graphql.json' => fn ($r) => Http::response(['data' => str_contains($r['query'], 'shop {') ? ['shop' => ['name' => 'Demo', 'currencyCode' => 'USD']] : ['products' => $e = ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]], 'orders' => $e]]),
        ]);
        $state = Cache::get("oauth:{$q['state']}");
        $this->get('/integrations/shopify/callback?'.http_build_query(['hmac' => 'bad'] + $signed))->assertRedirectContains('error=');
        Cache::put("oauth:{$q['state']}", $state, 600);
        $this->get('/integrations/shopify/callback?'.http_build_query($signed))->assertRedirect('/connect/shopify?connected=1');
        $this->get('/integrations/shopify/callback?'.http_build_query($signed))->assertRedirectContains('error=');
        $this->assertSame('at', $this->inTenant($tenant, fn () => Integration::sole()->credentials['access_token']));
    }

    public function test_expired_shopify_token_is_refreshed_before_use(): void
    {
        config(['growvia.shopify.client_id' => 'id', 'growvia.shopify.client_secret' => 'sec']);
        [, $tenant] = $this->workspace();
        Http::fake([
            '*/oauth/access_token' => Http::response(['access_token' => 'new', 'refresh_token' => 'rt2', 'expires_in' => 3600, 'scope' => 'read_products']),
            '*/graphql.json' => Http::response(['data' => ['shop' => ['name' => 'Demo', 'currencyCode' => 'USD']]]),
        ]);
        $this->inTenant($tenant, function () {
            $store = app(Stores::class)->connect('shopify', 'Demo', 'demo.myshopify.com', ['credentials' => ['access_token' => 'old', 'refresh_token' => 'rt'], 'expires_at' => now()->subMinute()]);
            $this->assertTrue(app(Stores::class)->check($store));
            $this->assertSame('rt2', $store->integration->fresh()->credentials['refresh_token']);
        });
        Http::assertSent(fn ($r) => $r->hasHeader('X-Shopify-Access-Token', 'new'));
    }
}
