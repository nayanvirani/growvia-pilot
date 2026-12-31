<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\MonthFigure;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncRun;
use App\Reports\Progress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgressTest extends TestCase
{
    use RefreshDatabase;

    private function sell(Store $store, string $at, float $total, string $currency = 'INR', string $status = 'paid', string $ref = 'x'): void
    {
        $order = Order::create(['store_id' => $store->id, 'external_id' => uniqid('', true), 'status' => $status, 'total' => $total, 'currency' => $currency, 'placed_at' => $at]);
        OrderItem::create(['order_id' => $order->id, 'product_ref' => $ref, 'title' => $ref, 'quantity' => 1, 'total' => $total]);
    }

    private function shop(string $name = 'shop'): Store
    {
        return Store::create(['name' => $name, 'platform' => 'shopify', 'domain' => "{$name}.example", 'status' => 'connected', 'last_synced_at' => now()]);
    }

    private function figure(array $overview, string $key): array
    {
        return collect($overview['compare'])->firstWhere('key', $key);
    }

    public function test_the_month_before_is_compared_with_the_newest_one(): void
    {
        $this->travelTo('2026-12-10 12:00');
        [$user, $tenant] = $this->workspace();
        $tenant->forceFill(['timezone' => 'Asia/Kolkata', 'created_at' => '2026-10-20 12:00'])->save();
        $this->inTenant($tenant, function () {
            $shop = $this->shop();
            $this->sell($shop, '2026-08-01 10:00', 5);
            $this->sell($shop, '2026-09-10 10:00', 100);
            $this->sell($shop, '2026-09-30 19:00', 50); // Already October in India.
            $this->sell($shop, '2026-11-05 10:00', 300);
            $this->sell($shop, '2026-11-06 10:00', 70, 'EUR');
            $this->sell($shop, '2026-11-07 10:00', 900, 'INR', 'refunded');
        });
        $this->as($user, $tenant)->getJson('/api/progress')->assertOk()->assertJsonPath('start', null)->assertJsonPath('currency', 'INR')->assertJsonPath('choices.0', '2026-11');
        $this->as($user, $tenant)->putJson('/api/progress/2026-09', ['figures' => ['visits' => 5]])->assertStatus(422);
        $this->as($user, $tenant)->putJson('/api/progress', ['start' => '2026-12', 'currency' => 'INR', 'targets' => []])->assertStatus(422);
        $this->as($user, $tenant)->putJson('/api/progress', ['start' => '2026-09', 'currency' => 'INR', 'targets' => ['sales' => 250, 'hours' => 10, 'visits' => null]])->assertOk();
        $this->as($user, $tenant)->putJson('/api/progress/2026-09', ['figures' => ['visits' => 200, 'hours' => 30]])->assertOk();
        $data = $this->as($user, $tenant)->putJson('/api/progress/2026-11', ['figures' => ['visits' => 300, 'hours' => 12, 'inquiries' => 0]])->assertOk()->assertJsonCount(3, 'months')->json();

        $this->assertEquals(['key' => 'sales', 'before' => 100, 'latest' => ['month' => '2026-11', 'value' => 300], 'target' => 250, 'change' => 200, 'reached' => true], $this->figure($data, 'sales'));
        $this->assertEquals([1, 2], [$this->figure($data, 'orders')['before'], $this->figure($data, 'orders')['latest']['value']]);
        $this->assertSame(50, $this->figure($data, 'visits')['change']);
        $this->assertFalse($this->figure($data, 'hours')['reached']);
        // Nobody knows the inquiries of September, and the workspace did not exist then.
        $this->assertNull($this->figure($data, 'inquiries')['before']);
        $this->assertNull($this->figure($data, 'leads')['before']);
        $this->assertSame(0, $this->figure($data, 'leads')['latest']['value']);

        // A typed figure counts before the shop's, and an empty one gives it back.
        $this->assertEquals(400, $this->figure($this->as($user, $tenant)->putJson('/api/progress/2026-11', ['figures' => ['sales' => 400]])->json(), 'sales')['latest']['value']);
        $this->assertEquals(300, $this->figure($this->as($user, $tenant)->putJson('/api/progress/2026-11', ['figures' => ['sales' => null]])->json(), 'sales')['latest']['value']);

        // The start stays known when old orders are deleted, but not in another currency.
        $this->inTenant($tenant, fn () => Order::where('placed_at', '<', '2026-10-15')->delete());
        $this->assertEquals(100, $this->figure($this->as($user, $tenant)->getJson('/api/progress')->json(), 'sales')['before']);
        $this->assertNull($this->figure($this->as($user, $tenant)->putJson('/api/progress', ['start' => '2026-09', 'currency' => 'EUR', 'targets' => []])->assertOk()->json(), 'sales')['before']);
    }

    public function test_a_new_shop_does_not_look_like_growth(): void
    {
        $this->travelTo('2026-12-10 12:00');
        [$user, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $old = $this->shop('old');
            $this->sell($old, '2026-08-01 10:00', 100);
            $this->sell($old, '2026-09-10 10:00', 100);
            $this->sell($this->shop('new'), '2026-10-15 10:00', 100);
        });
        $data = $this->as($user, $tenant)->putJson('/api/progress', ['start' => '2026-09', 'currency' => 'INR', 'targets' => []])->assertOk()->json();
        $this->assertNull($this->figure($data, 'sales')['before']);
        $this->assertSame('2026-11', $this->figure($data, 'sales')['latest']['month']);
        // A shop that is no longer updated says nothing about later months.
        $this->inTenant($tenant, fn () => Store::where('name', 'old')->update(['last_synced_at' => '2026-11-15 10:00']));
        $this->assertNull($this->figure($this->as($user, $tenant)->getJson('/api/progress')->json(), 'sales')['latest']);
    }

    public function test_each_new_month_is_asked_for_once_and_only_in_its_workspace(): void
    {
        $this->travelTo('2026-11-10 12:00');
        [$user, $tenant] = $this->workspace();
        [$other, $theirs] = $this->workspace('Other');
        [$viewer, $third] = $this->workspace('Third', 'viewer');
        $this->as($user, $tenant)->putJson('/api/progress', ['start' => '2026-10', 'currency' => 'INR', 'targets' => []])->assertOk()->assertJsonCount(1, 'months');
        $this->as($viewer, $third)->putJson('/api/progress', ['start' => '2026-10', 'currency' => 'INR', 'targets' => []])->assertForbidden();
        $this->as($other, $theirs)->getJson('/api/progress')->assertJsonPath('start', null);
        $ask = fn () => $this->inTenant($tenant->fresh(), fn () => (new Progress($tenant->fresh()))->monthly());
        $this->assertFalse($ask());
        $this->travelTo('2026-12-01 09:00');
        $this->artisan('growvia:tick --sync')->assertSuccessful();
        $this->assertFalse($ask());
        $this->inTenant($tenant, function () {
            $this->assertSame(1, Alert::where('link', '/analytics/progress')->count());
            $this->assertSame(['2026-10', '2026-11'], MonthFigure::orderBy('month')->pluck('month')->all());
        });
        $this->inTenant($theirs, fn () => $this->assertSame(0, Alert::where('link', '/analytics/progress')->count()));
    }

    public function test_products_nobody_buys_are_listed(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            [$old, $new, $stale] = array_map($this->shop(...), ['old', 'new', 'stale']);
            $stale->update(['last_synced_at' => now()->subDays(9)]);
            $make = fn (Store $s, string $ref, ?int $stock, int $age, float $price = 10) => Product::create(['store_id' => $s->id, 'external_id' => $ref, 'title' => "{$s->name} {$ref}", 'stock' => $stock, 'price' => $price, 'currency' => 'INR', 'status' => 'active'])->forceFill(['created_at' => now()->subDays($age)])->save();
            foreach ([$old, $new, $stale] as $s) {
                $make($s, 'never', 5, 90);
            }
            $make($old, 'long ago', 5, 90, 50);
            $make($old, 'selling', 5, 90);
            $make($old, 'returned', 1, 90);
            $make($old, 'empty', 0, 90);
            $make($old, 'unknown', null, 90);
            $make($old, 'fresh', 5, 5);
            $this->sell($old, now()->subDays(70), 1, ref: 'long ago');
            $this->sell($stale, now()->subDays(70), 1, ref: 'long ago');
            $this->sell($old, now()->subDays(5), 1, ref: 'selling');
            $this->sell($new, now()->subDays(5), 1, ref: 'selling');
            $this->sell($old, now()->subDays(5), 1, status: 'refunded', ref: 'returned');
        });
        $titles = fn () => array_column($this->as($user, $tenant)->getJson('/api/products/still')->assertOk()->json('page.data'), 'title');
        $this->assertSame(['old long ago', 'old never', 'old returned'], $titles());
        // Products of the first import can be older than they look here.
        $this->inTenant($tenant, fn () => SyncRun::create(['store_id' => Store::where('name', 'old')->value('id'), 'resource' => 'products', 'status' => 'succeeded', 'initial' => true, 'finished_at' => now()->subDays(4)]));
        $this->assertContains('old fresh', $titles());
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->getJson('/api/products/still')->assertJsonCount(0, 'page.data');
    }
}
