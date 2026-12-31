<?php

namespace Tests\Feature;

use App\Jobs\SendContacts;
use App\Jobs\SyncStore;
use App\Models\Alert;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncRun;
use App\Stores\Stores;
use App\Support\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LargeShopTest extends TestCase
{
    use RefreshDatabase;

    /** A shop with this many full pages of products and no orders. Every answer takes some seconds. */
    private function slowShop($tenant, int $pages, int $seconds): Store
    {
        Http::fake(function ($request) use ($pages, $seconds) {
            if (str_contains($request->url(), '/orders')) {
                return Http::response([]);
            }
            $this->travel($seconds)->seconds();
            $page = (int) ($request['page'] ?? 1);

            return Http::response($page > $pages ? [] : array_map(fn ($i) => ['id' => $page * 100 + $i, 'name' => "Product {$page}-{$i}", 'price' => '10.00', 'status' => 'publish', 'images' => [], 'attributes' => []], range(1, 50)));
        });

        return $this->inTenant($tenant, fn () => app(Stores::class)->connect('woocommerce', 'Big shop', 'https://shop.example', ['credentials' => ['consumer_key' => 'a', 'consumer_secret' => 'b', 'webhook_secret' => 'c']]));
    }

    public function test_a_large_shop_is_loaded_in_short_parts_so_others_get_their_turn(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->slowShop($tenant, 6, 20);
        $parts = 0;
        Event::listen(JobProcessed::class, function ($e) use (&$parts) {
            $parts += $e->job->resolveName() === SyncStore::class ? 1 : 0;
        });
        $this->inTenant($tenant, function () use ($store, &$parts) {
            app(Stores::class)->sync($store);
            $this->assertSame(300, Product::count());
            $run = SyncRun::where('resource', 'products')->sole();
            $this->assertSame(['succeeded', 300], [$run->status, $run->processed]);
            $this->assertGreaterThanOrEqual(5, $parts, 'One job held the worker for the whole shop.');
        });
    }

    public function test_a_shop_that_never_ends_is_stopped(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->slowShop($tenant, 40, 7200);
        $this->inTenant($tenant, function () use ($store) {
            app(Stores::class)->sync($store);
            $run = SyncRun::where('resource', 'products')->sole();
            $this->assertSame('failed', $run->status);
            $this->assertStringContainsString('more than a day', $run->error);
        });
    }

    public function test_many_customers_go_to_mailchimp_in_parts_and_a_cut_off_is_told(): void
    {
        [, $tenant] = $this->workspace();
        Http::fake(function ($request) {
            $this->travel(40)->seconds();

            return Http::response(['total_created' => count($request['members']) - 1, 'error_count' => 1]);
        });
        $this->inTenant($tenant, function () use ($tenant) {
            $account = ChannelAccount::create(['provider' => 'mailchimp', 'external_id' => 'm1', 'name' => 'Mail', 'status' => 'connected', 'credentials' => ['access_token' => 't', 'dc' => 'us1'], 'options' => []]);
            foreach (array_chunk(range(1, 1200), 300) as $part) {
                Contact::insert(array_map(fn ($i) => ['tenant_id' => $tenant->id, 'email' => "c{$i}@example.com", 'status' => 'subscribed'], $part));
            }
            SendContacts::dispatch($account->id, $tenant->id, 'l1', 'News');
            Http::assertSentCount(3);
            $this->assertSame(0, Contact::whereNull('sent_to')->count());
            $this->assertStringStartsWith('1197 customers were added to News. 3 were not', Alert::sole()->message);

            (new SendContacts($account->id, $tenant->id, 'l1', 'News'))->failed(null);
            $this->assertStringContainsString('cut off', Alert::latest('id')->first()->message);
        });
    }

    public function test_a_shop_address_that_cannot_be_found_is_named_as_the_reason(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->slowShop($tenant, 1, 0);
        SafeHttp::$resolver = fn () => [];
        $this->inTenant($tenant, function () use ($store) {
            app(Stores::class)->sync($store);
            $run = SyncRun::where('resource', 'products')->sole();
            $this->assertSame('retryable', $run->error_type);
            $this->assertStringContainsString('Could not find shop.example', $run->error);
            $this->assertNotNull($store->integration->refresh()->failing_since);
        });
    }
}
