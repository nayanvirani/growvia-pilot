<?php

namespace Tests\Feature;

use App\Ai\AiException;
use App\Ai\Prompts;
use App\Billing\PlanLimits;
use App\Catalog\Catalog;
use App\Models\Admin;
use App\Models\AiUsage;
use App\Models\ContentItem;
use App\Models\Icp;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ServiceProvider;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Platform\Backup;
use App\Stores\EtsyConnector;
use App\Stores\ShopifyConnector;
use App\Stores\WooCommerceConnector;
use App\Support\UserError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Product variants, lead decisions, daily caps, prompt versions, reliability figures and backups. */
class ControlTest extends TestCase
{
    use RefreshDatabase;

    private function shop(string $platform, string $domain, array $credentials): Integration
    {
        $store = Store::create(['platform' => $platform, 'name' => 'Shop', 'domain' => $domain, 'currency' => 'INR', 'status' => 'connected']);

        return Integration::create(['store_id' => $store->id, 'uuid' => (string) Str::uuid(), 'credentials' => $credentials])->load('store');
    }

    /* ---------- variants ---------- */
    public function test_variants_are_read_from_each_kind_of_store(): void
    {
        [, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $variant = fn ($title, $stock) => ['id' => "gid/{$title}", 'title' => $title, 'sku' => "S-{$title}", 'price' => '10.00', 'inventoryQuantity' => $stock];
            $node = fn ($id, $variants) => ['id' => $id, 'title' => 'Scarf', 'descriptionHtml' => '', 'status' => 'ACTIVE', 'totalInventory' => 4, 'tracksInventory' => true, 'onlineStoreUrl' => null, 'vendor' => '', 'productType' => '', 'seo' => [], 'media' => ['nodes' => []], 'variants' => ['nodes' => $variants]];
            $money = ['amount' => 1500, 'divisor' => 100, 'currency_code' => 'EUR'];
            Http::fake([
                'shop.myshopify.com/*' => Http::response(['data' => ['products' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [$node('1', [$variant('Red', 4), $variant('Blue', 0)]), $node('2', [$variant('Default Title', 4)])]]]]),
                'woo.example/wp-json/wc/v3/products/7/variations*' => Http::response([['id' => 71, 'sku' => 'A', 'price' => '99', 'stock_quantity' => 2, 'attributes' => [['name' => 'Size', 'option' => 'S'], ['name' => 'Colour', 'option' => 'Red']]], ['id' => 72, 'sku' => '', 'price' => '', 'stock_quantity' => null, 'attributes' => []]]),
                'woo.example/wp-json/wc/v3/products?*' => Http::response([['id' => 7, 'name' => 'Shirt', 'status' => 'publish', 'stock_quantity' => null, 'variations' => [71, 72]], ['id' => 8, 'name' => 'Cap', 'status' => 'publish', 'stock_quantity' => 9, 'variations' => []]]),
                '*/shops/1/listings?*' => Http::response(['count' => 1, 'results' => [['listing_id' => 5, 'title' => 'Mug', 'price' => $money, 'quantity' => 3, 'inventory' => ['products' => [
                    ['sku' => 'M1', 'is_deleted' => false, 'property_values' => [['property_name' => 'Colour', 'values' => ['Green']]], 'offerings' => [['quantity' => 3, 'price' => $money, 'is_deleted' => false]]],
                    ['sku' => '', 'is_deleted' => false, 'property_values' => [['property_name' => 'Colour', 'values' => ['White']]], 'offerings' => []],
                    ['sku' => 'old', 'is_deleted' => true, 'property_values' => [], 'offerings' => []],
                ]]]]]),
            ]);

            $shopify = app(ShopifyConnector::class)->fetchProducts($this->shop('shopify', 'shop.myshopify.com', ['access_token' => 't']), null, null)->items;
            $this->assertSame([['title' => 'Red', 'sku' => 'S-Red', 'price' => '10.00', 'stock' => 4], ['title' => 'Blue', 'sku' => 'S-Blue', 'price' => '10.00', 'stock' => 0]], $shopify[0]['options']);
            $this->assertNull($shopify[1]['options']);

            $woo = app(WooCommerceConnector::class)->fetchProducts($this->shop('woocommerce', 'https://woo.example', ['consumer_key' => 'k', 'consumer_secret' => 's']), null, null)->items;
            $this->assertSame(['S / Red', 'Variant 72'], array_column($woo[0]['options'], 'title'));
            $this->assertSame([2, 9], array_column($woo, 'stock'));
            $this->assertNull($woo[1]['options']);

            $etsy = app(EtsyConnector::class)->fetchProducts($this->shop('etsy', 'etsy.com/shop/1', ['access_token' => '9.t', 'shop_id' => 1]), null, null)->items;
            $this->assertSame(['Green', 'White'], array_column($etsy[0]['options'], 'title'));
            $this->assertSame([3, null], array_column($etsy[0]['options'], 'stock'));

            // A message from the store that does not list the variants must not wipe them.
            $store = Store::where('platform', 'woocommerce')->first();
            app(Catalog::class)->saveProducts($store, $woo);
            app(Catalog::class)->saveProducts($store, [app(WooCommerceConnector::class)->parseWebhook('product.updated', ['id' => 7, 'name' => 'New shirt', 'status' => 'publish', 'variations' => [71, 72]])['item']]);
            $shirt = Product::where('external_id', '7')->first();
            $this->assertSame(['New shirt', 2], [$shirt->title, count($shirt->options)]);
        });
    }

    /* ---------- daily cap ---------- */
    public function test_a_daily_cap_stops_ai_until_tomorrow_and_zero_means_no_cap(): void
    {
        [, $tenant] = $this->workspace();
        $plan = Plan::findOrFail($tenant->plan_id);
        $plan->update(['limits' => ['ai_daily' => 2] + $plan->limits]);
        $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(12, 0));
        $spend = fn (int $n) => $this->inTenant($tenant->fresh(), fn () => app(PlanLimits::class)->spend($n, ['task' => 't']));
        $spend(2);
        try {
            $spend(1);
            $this->fail('The cap was ignored.');
        } catch (AiException $e) {
            $this->assertTrue($e->retryAt->equalTo(now()->addDay()->startOfDay()));
        }
        $this->assertSame(['ai_daily', 2, 2], $this->inTenant($tenant->fresh(), fn () => array_values(array_intersect_key(collect(app(PlanLimits::class)->summary())->firstWhere('key', 'ai_daily'), ['key' => 1, 'used' => 1, 'limit' => 1]))));

        $this->travel(1)->days();
        $spend(1);
        $plan->update(['limits' => ['ai_daily' => 0] + $plan->limits]);
        $spend(5);
        $this->assertNull($this->inTenant($tenant->fresh(), fn () => collect(app(PlanLimits::class)->summary())->firstWhere('key', 'ai_daily')));
        $this->travelBack();
    }

    /* ---------- leads ---------- */
    public function test_several_leads_are_decided_at_once_only_in_the_own_workspace(): void
    {
        [$user, $tenant] = $this->workspace();
        [, $other] = $this->workspace('Other');
        $make = fn (Tenant $t, string $name) => $this->inTenant($t, fn () => Lead::create(['company' => $name, 'dedupe_key' => $name])->id);
        [$a, $b, $foreign] = [$make($tenant, 'a'), $make($tenant, 'b'), $make($other, 'c')];

        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => [$a, $b, $foreign], 'status' => 'qualified'])->assertOk()->assertExactJson(['changed' => 2]);
        $this->assertSame('new', $this->inTenant($other, fn () => Lead::find($foreign)->status));
        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => [$a], 'status' => 'suppressed'])->assertOk();
        // The do-not-contact list is final.
        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => [$a, $b], 'status' => 'contacted'])->assertExactJson(['changed' => 1]);
        $this->assertSame(['suppressed', 'contacted'], $this->inTenant($tenant, fn () => [Lead::find($a)->status, Lead::find($b)->status]));
        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => [$b], 'status' => 'nonsense'])->assertUnprocessable();
        [$reader, $theirs] = $this->workspace('Readers', 'readonly');
        $this->as($reader, $theirs)->postJson('/api/leads/many', ['ids' => [$b], 'status' => 'lost'])->assertForbidden();
    }

    public function test_answers_change_the_score_of_similar_companies(): void
    {
        [$user, $tenant] = $this->workspace();
        [$cafe, $gift, $others] = $this->inTenant($tenant, function () {
            $icp = Icp::create(['name' => 'Shops', 'product_category' => 'linen', 'countries' => ['India'], 'business_types' => ['Cafe', 'Gift shop']]);
            $lead = fn ($name, $kind) => Lead::create(['company' => $name, 'dedupe_key' => $name, 'country' => 'India', 'business_type' => $kind, 'icp_id' => $icp->id, 'fit_score' => 50, 'status' => 'new'])->id;

            return [$lead('cafe', 'Cafe'), $lead('gift', 'Gift shop'), array_map(fn ($n) => $lead("x{$n}", 'Cafe'), [1, 2, 3])];
        });
        $score = fn ($id) => $this->inTenant($tenant, fn () => Lead::find($id)->fit_score);
        foreach (array_slice($others, 0, 2) as $id) {
            $this->as($user, $tenant)->patchJson("/api/leads/{$id}", ['status' => 'lost'])->assertOk();
        }
        $this->assertSame(50, $score($cafe), 'Two answers are not enough to learn from.');
        $this->as($user, $tenant)->patchJson("/api/leads/{$others[2]}", ['status' => 'lost'])->assertOk();
        $this->assertSame([35, 50], [$score($cafe), $score($gift)]);
        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => $others, 'status' => 'won'])->assertOk();
        $this->assertSame([65, 50], [$score($cafe), $score($gift)]);
        $this->as($user, $tenant)->getJson("/api/leads/{$cafe}")->assertJsonFragment(['label' => '3 of 3 similar companies replied or bought', 'points' => 15, 'max' => 0]);
    }

    /* ---------- reworking and prompt versions ---------- */
    public function test_only_approved_texts_are_reworked_and_the_ai_gets_the_whole_text(): void
    {
        [$user, $tenant] = $this->workspace();
        ServiceProvider::create(['kind' => 'ai', 'driver' => 'custom', 'name' => 'one', 'position' => 1, 'config' => ['key' => 'k', 'url' => 'https://one.example/v1', 'model' => 'm']]);
        Http::fake(['*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode(['title' => 'T', 'body' => 'B', 'hashtags' => [], 'image_idea' => '', 'to_confirm' => []])], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'Summer', 'body' => 'Our runner is woven in Jaipur.', 'status' => 'draft']));
        $body = ['type' => 'email', 'brief' => 'Summer', 'parent_id' => $item->id];
        $this->as($user, $tenant)->postJson('/api/content', $body)->assertUnprocessable();
        Http::assertNothingSent();

        $this->inTenant($tenant, fn () => $item->update(['status' => 'approved']));
        $id = $this->as($user, $tenant)->postJson('/api/content', $body)->assertCreated()->json('id');
        Http::assertSent(fn (Request $r) => str_contains($r->body(), 'woven in Jaipur') && str_contains($r->body(), 'Rework approved_text'));
        $this->inTenant($tenant, function () use ($id, $item) {
            $new = ContentItem::find($id);
            $this->assertSame([$item->id, 'draft', Prompts::version()], [$new->parent_id, $new->status, $new->prompt_version]);
            $this->assertSame(Prompts::version(), AiUsage::latest('id')->first()->prompt_version);
        });
    }

    /* ---------- reliability ---------- */
    public function test_reliability_counts_only_the_period_and_needs_a_super_admin(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $shop = $this->shop('woocommerce', 'https://woo.example', []);
            foreach ([['succeeded', null, 1], ['succeeded', null, 2], ['failed', 'permission', 3], ['failed', 'revoked', 20]] as [$status, $type, $days]) {
                SyncRun::create(['store_id' => $shop->store_id, 'resource' => 'products', 'status' => $status, 'error_type' => $type, 'finished_at' => now()->subDays($days)]);
            }
            $event = WebhookEvent::create(['integration_id' => $shop->id, 'delivery_id' => 'd', 'topic' => 't', 'status' => 'processed']);
            DB::table('webhook_events')->where('id', $event->id)->update(['created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(4)]);
        });
        $this->as($user, $tenant)->getJson('/api/admin/reliability')->assertUnauthorized();
        $root = Admin::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'rootpass123']);
        $this->withHeader('Referer', config('app.url'))->actingAs($root, 'admin');
        $week = $this->getJson('/api/admin/reliability')->assertOk()->json();
        $this->assertSame(['good' => 2, 'bad' => 1], $week['work']['sync']);
        $this->assertSame([1, 60, 0], [$week['webhooks']['handled'], $week['webhooks']['delay'], $week['webhooks']['waiting']]);
        $this->assertSame('permission', $week['errors'][0]['error_type']);
        $this->assertSame([1, 1], [$week['use']['workspaces'], $week['use']['features']['store']]);
        $this->assertSame(2, $this->getJson('/api/admin/reliability?days=30')->json('work.sync.bad'));
        $this->getJson('/api/admin/reliability?days=9999')->assertUnprocessable();
    }

    /* ---------- backups ---------- */
    public function test_a_failed_backup_is_reported_to_the_super_admin(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('A real copy cannot be made inside the transaction of a test.');
        }
        $root = storage_path('framework/testing/backup');
        File::ensureDirectoryExists($root);
        $old = $this->app->storagePath();
        $this->app->useStoragePath($root);
        try {
            app(Backup::class)->run();
            $this->fail('SQLite cannot be backed up this way.');
        } catch (UserError) {
            $this->assertNotEmpty(Backup::status()['failed_at']);
            $this->artisan('growvia:backup --check')->expectsOutputToContain('no backup yet')->assertFailed();
        } finally {
            $this->app->useStoragePath($old);
            File::deleteDirectory($root);
        }
    }
}
