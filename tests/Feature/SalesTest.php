<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Stores\Stores;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What was sold, whether a new listing helped, and moving planned texts. */
class SalesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function store($tenant): Store
    {
        return $this->inTenant($tenant, fn () => app(Stores::class)->connect('woocommerce', 'Shop', 'https://shop.example', ['credentials' => ['consumer_key' => 'a', 'consumer_secret' => 'b']]));
    }

    private function order(string $at, int $pieces, float $total, array $more = []): array
    {
        return $more + ['external_id' => 'o'.++$this->n, 'total' => $total, 'currency' => 'INR', 'status' => 'completed', 'placed_at' => $at, 'lines' => [['product_ref' => '9', 'title' => 'Scarf', 'quantity' => $pieces, 'total' => $total]]];
    }

    private function save($tenant, Store $store, array $orders): void
    {
        $this->inTenant($tenant, fn () => app(Catalog::class)->saveOrders($store, $orders, true));
    }

    public function test_sales_follow_the_day_of_the_workspace_and_leave_out_lost_orders(): void
    {
        $this->travelTo('2027-03-10 12:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'Asia/Kolkata']);
        $store = $this->store($tenant);
        $product = $this->inTenant($tenant, fn () => Product::create(['store_id' => $store->id, 'external_id' => '9', 'title' => 'Silk scarf', 'score' => 40]));
        $this->save($tenant, $store, [
            $this->order('2027-03-08T19:00:00Z', 2, 200), // Already 9 March in India.
            $this->order('2027-03-10T05:00:00Z', 1, 100),
            $this->order('2027-03-10T05:00:00Z', 9, 900, ['status' => 'canceled']),
            $this->order('2027-03-10T05:00:00Z', 1, 20, ['currency' => 'USD']),
            $this->order('2027-03-01T05:00:00Z', 1, 150),
        ]);
        $sales = $this->as($user, $tenant)->getJson('/api/analytics?days=7')->assertOk()->json('sales');
        $this->assertSame(['2027-03-04', '2027-03-10'], [$sales['dates'][0], $sales['dates'][6]]);
        $this->assertEquals(['INR', 2, 300, 150, [0, 0, 0, 0, 0, 200, 100]], array_values(array_intersect_key($sales['currencies'][0], array_flip(['currency', 'orders', 'total', 'earlier', 'points']))));
        $this->assertSame('USD', $sales['currencies'][1]['currency']);
        $this->assertFalse($sales['comparable']);
        $this->save($tenant, $store, [$this->order('2027-01-01T05:00:00Z', 1, 1)]);
        $this->as($user, $tenant)->getJson('/api/analytics?days=7')->assertJsonPath('sales.comparable', true);
        $this->assertEquals([$product->id, 'Silk scarf', 3, 300], [$sales['best'][0]['id'], $sales['best'][0]['title'], $sales['best'][0]['units'], $sales['best'][0]['total']]);
        $this->assertCount(13, $this->as($user, $tenant)->getJson('/api/analytics?days=91')->assertOk()->json('sales.dates'));
        $this->as($user, $tenant)->getJson('/api/analytics?days=5')->assertUnprocessable();
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->getJson('/api/analytics')->assertOk()->assertJsonPath('sales.currencies', [])->assertJsonPath('sales.best', []);
    }

    public function test_order_lines_are_replaced_when_an_order_changes(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->store($tenant);
        $order = $this->order('2027-01-01T00:00:00Z', 3, 300);
        $this->save($tenant, $store, [$order]);
        $id = $this->inTenant($tenant, fn () => OrderItem::sole()->id);
        $this->save($tenant, $store, [$order]);
        $this->assertSame($id, $this->inTenant($tenant, fn () => OrderItem::sole()->id));
        $order['total'] = 200;
        $order['lines'][0]['quantity'] = 2;
        $this->save($tenant, $store, [$order]);
        $this->assertSame(2, $this->inTenant($tenant, fn () => OrderItem::sole()->quantity));
        $this->inTenant($tenant, fn () => Order::sole()->delete());
        $this->assertSame(0, $this->inTenant($tenant, fn () => OrderItem::count()));
    }

    public function test_new_listings_are_compared_over_equal_times(): void
    {
        $this->travelTo('2027-03-31 12:00:00');
        [$user, $tenant] = $this->workspace();
        $store = $this->store($tenant);
        $this->inTenant($tenant, function () use ($store) {
            foreach (['9' => 10, '10' => 25, '11' => 3] as $ref => $ago) {
                $p = Product::create(['store_id' => $store->id, 'external_id' => (string) $ref, 'title' => "P{$ref}"]);
                Approval::create(['action_type' => 'publish_product', 'title' => 'x', 'status' => 'executed', 'executed_at' => now()->subDays($ago), 'payload' => ['product_id' => $p->id, 'changes' => []]]);
            }
        });
        $this->save($tenant, $store, [$this->order('2027-03-08T12:00:00Z', 5, 5), $this->order('2027-03-15T12:00:00Z', 1, 1), $this->order('2027-03-25T12:00:00Z', 4, 4), $this->order('2027-03-26T12:00:00Z', 7, 7, ['status' => 'refunded'])]);
        $rows = collect($this->as($user, $tenant)->getJson('/api/analytics')->assertOk()->json('listings'))->keyBy('title');
        $this->assertSame([10, 1, 4], [$rows['P9']['days'], $rows['P9']['before'], $rows['P9']['after']]);
        $this->assertNull($rows['P10']['before']); // Orders are only known from 8 March on.
        $this->assertArrayNotHasKey('P11', $rows); // Too early to say.
    }

    public function test_woocommerce_and_shopify_orders_bring_their_lines(): void
    {
        [, $tenant] = $this->workspace();
        $store = $this->store($tenant);
        Http::fake(['shop.example/*' => Http::response([['id' => 1, 'total' => '30', 'currency' => 'INR', 'status' => 'completed', 'date_created_gmt' => '2027-01-01T00:00:00', 'line_items' => [['product_id' => 9, 'name' => 'Scarf - Blue', 'parent_name' => 'Scarf', 'quantity' => 2, 'total' => '30.00'], ['product_id' => 0, 'name' => 'Gift wrap', 'parent_name' => null, 'quantity' => 1, 'total' => '0']]]])]);
        $page = $this->inTenant($tenant, fn () => app(Stores::class)->connector('woocommerce')->fetchOrders($store->integration, null, null));
        $this->assertEquals([['product_ref' => '9', 'title' => 'Scarf', 'quantity' => 2, 'total' => '30.00'], ['product_ref' => null, 'title' => 'Gift wrap', 'quantity' => 1, 'total' => '0']], $page->items[0]['lines']);

        // Shopify calls the query too big twice, then accepts the smaller page.
        config(['growvia.shopify.enabled' => true, 'growvia.shopify.client_id' => 'i', 'growvia.shopify.client_secret' => 's']);
        $sizes = [];
        Http::fake(['a.myshopify.com/*' => function ($r) use (&$sizes) {
            $sizes[] = $first = ((array) $r['variables'])['first'];
            $money = fn ($n) => ['shopMoney' => ['amount' => $n, 'currencyCode' => 'USD']];

            return Http::response($first > 12 ? ['errors' => [['message' => 'Too big', 'extensions' => ['code' => 'MAX_COST_EXCEEDED']]]] : ['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [
                ['id' => 'g1', 'createdAt' => '2027-01-01T00:00:00Z', 'displayFinancialStatus' => 'PAID', 'currentTotalPriceSet' => $money('20'), 'lineItems' => ['nodes' => [['title' => 'Mug', 'quantity' => 4, 'currentQuantity' => 1, 'product' => null, 'discountedTotalSet' => $money('40.00')]]]],
            ]]]]);
        }]);
        $shopify = $this->inTenant($tenant, fn () => app(Stores::class)->connect('shopify', 'S', 'a.myshopify.com', ['credentials' => ['access_token' => 't']]));
        $page = $this->inTenant($tenant, fn () => app(Stores::class)->connector('shopify')->fetchOrders($shopify->integration, null, null));
        $this->assertSame([50, 25, 12], $sizes);
        $this->assertEquals(['product_ref' => null, 'title' => 'Mug', 'quantity' => 1, 'total' => 10.0], $page->items[0]['lines'][0]);
    }

    public function test_a_planned_text_moves_without_a_new_approval(): void
    {
        [$user, $tenant] = $this->workspace();
        [$writer] = $this->workspace('Other');
        $tenant->users()->attach($writer, ['role' => 'marketer']);
        [$item, $approval] = $this->inTenant($tenant, function () {
            $at = now()->addDay();
            $item = ContentItem::create(['type' => 'social_caption', 'title' => 'T', 'body' => 'B', 'status' => 'scheduled', 'scheduled_at' => $at]);

            return [$item, Approval::create(['action_type' => 'publish_channel', 'title' => 'x', 'content_item_id' => $item->id, 'status' => 'approved', 'payload' => ['account_id' => 1, 'body' => 'B', 'publish_at' => $at->toIso8601String()]])];
        });
        $new = now()->addDays(3)->startOfHour();
        $this->as($writer, $tenant)->postJson("/api/content/{$item->id}/move", ['scheduled_at' => $new->toIso8601String()])->assertUnprocessable();
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/move", ['scheduled_at' => now()->subHour()->toIso8601String()])->assertUnprocessable();
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/move", ['scheduled_at' => $new->toIso8601String()])->assertOk()->assertJsonPath('status', 'scheduled');
        $approval = $this->inTenant($tenant, fn () => $approval->fresh());
        $this->assertSame(['approved', 'B', $new->utc()->toIso8601String()], [$approval->status, $approval->payload['body'], $approval->payload['publish_at']]);

        // The old time passes and nothing goes out.
        Http::fake();
        $this->travel(2)->days();
        $this->artisan('growvia:tick')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('approved', $this->inTenant($tenant, fn () => $approval->fresh()->status));

        $this->inTenant($tenant, fn () => $approval->update(['status' => 'executing']));
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/move", ['scheduled_at' => now()->addDays(5)->toIso8601String()])->assertUnprocessable();
        [$other, $theirs] = $this->workspace('Third');
        $this->as($other, $theirs)->postJson("/api/content/{$item->id}/move", ['scheduled_at' => now()->addDays(5)->toIso8601String()])->assertNotFound();
    }
}
