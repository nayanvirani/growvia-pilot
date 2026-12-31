<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Alert;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Reports\Metrics;
use App\Reports\Unusual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PilotTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    public function test_a_drop_in_orders_is_told_once_and_only_with_fresh_data(): void
    {
        [$user, $tenant] = $this->shop([5, 21, 20, 22, 20, 21, 20, 19, 20]);
        $find = fn () => $this->inTenant($tenant, fn () => array_column(Unusual::find(), 'text', 'key'));
        $this->assertSame(['drop' => 'Fewer orders than usual: 5 in 7 days. A usual week has about 20.'], $find());

        SyncRun::acrossTenants()->update(['finished_at' => now()->subDays(2)]);
        $this->assertSame([], $find());
        SyncRun::acrossTenants()->update(['finished_at' => now()]);

        $this->artisan('growvia:tick', ['--sync' => true]);
        $this->travel(1)->days();
        SyncRun::acrossTenants()->update(['finished_at' => now()]);
        $this->artisan('growvia:tick', ['--sync' => true]);
        $this->assertSame(1, Alert::acrossTenants()->where('message', 'like', 'Fewer orders%')->count());
        $this->as($user, $tenant)->getJson('/api/home')->assertOk()->assertJsonPath('unusual.0.key', 'drop')->assertJsonPath('unusual.0.good', false);
        $this->travel(3)->days();
        $this->as($user, $tenant)->getJson('/api/home')->assertOk()->assertJsonPath('unusual', []);

        $report = $this->inTenant($tenant, fn () => app(Metrics::class)->weekly());
        $this->assertSame([], $report->metrics['unusual']); // The last sync is old again.
    }

    public function test_usual_ups_and_downs_and_small_shops_stay_quiet(): void
    {
        foreach ([[15, 21, 20, 22, 14, 21, 20, 19, 20], [0, 3, 4, 2, 5, 3, 4, 3, 2], [30, 21, 20, 32, 20, 21, 20, 19, 20]] as $weeks) {
            [, $tenant] = $this->shop($weeks);
            $this->assertSame([], $this->inTenant($tenant, fn () => Unusual::find()));
        }
    }

    public function test_silence_jumps_cancelled_orders_and_a_stopped_product_are_found(): void
    {
        $keys = fn ($tenant) => $this->inTenant($tenant, fn () => array_column(Unusual::find(), 'key'));
        [, $silent] = $this->shop([20, 28, 28, 28, 28, 28, 28, 28, 28], newest: 3);
        $this->assertSame(['silent'], $keys($silent));
        [, $jump] = $this->shop([50, 21, 20, 22, 20, 21, 20, 19, 20]);
        $this->assertSame(['jump'], $keys($jump));

        [, $tenant] = $this->shop([20, 21, 20, 22, 20, 21, 20, 19, 20]);
        $this->inTenant($tenant, function () {
            foreach (range(1, 6) as $i) {
                Order::create(['store_id' => $this->store->id, 'external_id' => "lost{$i}", 'status' => 'refunded', 'total' => 5, 'currency' => 'INR', 'placed_at' => now()->subDays(1)]);
            }
            foreach (['Steady' => 5, 'Sold out' => 0] as $title => $stock) {
                Product::create(['store_id' => $this->store->id, 'external_id' => $title, 'title' => $title, 'status' => 'active', 'stock' => $stock]);
                foreach (Order::where('status', 'completed')->where('placed_at', '<', now()->subDays(7))->get() as $o) {
                    OrderItem::create(['order_id' => $o->id, 'product_ref' => $title, 'title' => $title, 'quantity' => 1, 'total' => 5]);
                }
            }
        });
        $id = $this->inTenant($tenant, fn () => Product::where('title', 'Steady')->value('id'));
        $this->assertSame(['lost', "product:{$id}"], $keys($tenant));
    }

    public function test_people_are_asked_after_two_weeks_and_super_admins_read_the_answers(): void
    {
        [$user, $tenant] = $this->workspace();
        $asked = fn () => $this->as($user->refresh(), $tenant)->getJson('/api/home')->assertOk()->json('ask_feedback');
        $tenant->update(['onboarded_at' => now()->subDays(10)]);
        $this->assertFalse($asked());
        $tenant->update(['onboarded_at' => now()->subDays(15)]);
        $this->assertTrue($asked());
        $this->as($user, $tenant)->postJson('/api/feedback', ['score' => 6])->assertUnprocessable();
        $this->as($user, $tenant)->postJson('/api/feedback', ['score' => 2])->assertCreated();
        $this->assertFalse($asked());
        $this->as($user, $tenant)->postJson('/api/feedback', ['score' => 5, 'hours_saved' => 4, 'would_pay' => 'yes', 'missing' => 'More colours'])->assertCreated();
        $reader = User::factory()->create();
        $tenant->users()->attach($reader->id, ['role' => 'readonly']);
        $this->as($reader, $tenant)->postJson('/api/feedback', ['score' => 3, 'hours_saved' => 1, 'would_pay' => 'no'])->assertCreated();

        $this->root()->getJson('/api/admin/feedback')->assertOk()->assertJsonPath('answers', 2)->assertJsonPath('average', 4)->assertJsonPath('scores', [1, 0, 1, 0, 0])
            ->assertJsonPath('hours', 2.5)->assertJsonPath('pay', ['yes' => 1, 'unsure' => 0, 'no' => 1])->assertJsonPath('page.total', 3)->assertJsonPath('page.data.1.missing', 'More colours');

        $user->forceFill(['feedback_at' => now()->subDays(91)])->save();
        $this->assertTrue($asked());
        config(['growvia.feedback_ask' => false]);
        $this->assertFalse($asked());
        [$client, $managed] = $this->workspace('Client');
        $managed->update(['parent_id' => $tenant->id]);
        $this->as($client, $managed)->postJson('/api/feedback', ['score' => 5])->assertForbidden();
        $this->assertSame(3, Feedback::acrossTenants()->count());
    }

    public function test_cost_of_a_new_customer_uses_the_months_with_an_amount(): void
    {
        $this->travelTo('2026-06-20 12:00:00');
        foreach (['A' => '2026-05-10', 'B' => '2026-06-01', 'C' => '2026-06-05'] as $name => $from) {
            [, $t] = $this->workspace($name);
            $this->inTenant($t, fn () => Payment::create(['plan_id' => $t->plan_id, 'amount' => 1200, 'currency' => 'INR', 'method' => 'upi', 'paid_on' => $from, 'cycle_start' => $from, 'cycle_end' => now()->parse($from)->addYear()->subDay()->toDateString()]));
        }
        $put = fn (string $month, $amount, string $currency = 'INR') => $this->root()->putJson('/api/admin/business/costs', compact('month', 'amount', 'currency'));
        $put('2026-07', 5)->assertUnprocessable();
        $put('2026-06', 999)->assertOk();
        $put('2026-06', 400)->assertOk()->assertJsonCount(1, 'costs');
        $put('2026-06', 30, 'EUR')->assertOk();
        $w = $this->root()->getJson('/api/admin/business')->assertOk()->json('winning');
        $w = array_column($w, null, 'currency');
        $this->assertEquals(['currency' => 'INR', 'spent' => 400, 'months' => 1, 'customers' => 2, 'each' => 200, 'payback' => 2], $w['INR']);
        $this->assertNull($w['EUR']['payback']); // Nobody pays in euros.
        $put('2026-06', 0, 'EUR')->assertOk()->assertJsonCount(1, 'winning');
    }

    /** A shop with this many orders per week, newest week first. @return array{0: User, 1: Tenant} */
    private function shop(array $weeks, int $newest = 0): array
    {
        $this->travelTo('2026-06-17 12:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'UTC', 'onboarded_at' => now()]);
        $this->inTenant($tenant, function () use ($weeks, $newest) {
            $this->store = Store::create(['platform' => 'woocommerce', 'name' => 'S', 'status' => 'connected']);
            SyncRun::create(['store_id' => $this->store->id, 'resource' => 'orders', 'status' => 'succeeded', 'finished_at' => now()]);
            Order::create(['store_id' => $this->store->id, 'external_id' => 'first', 'status' => 'completed', 'total' => 5, 'currency' => 'INR', 'placed_at' => now()->subWeeks(12)]);
            foreach ($weeks as $w => $n) {
                for ($i = 0; $i < $n; $i++) {
                    $hours = $w === 0 ? 24 * $newest + 1 + $i * intdiv(160 - 24 * $newest, $n) : 168 * $w + 1 + $i * intdiv(166, $n);
                    Order::create(['store_id' => $this->store->id, 'external_id' => "{$w}-{$i}", 'status' => 'completed', 'total' => 5, 'currency' => 'INR', 'placed_at' => now()->subHours($hours)]);
                }
            }
        });

        return [$user, $tenant];
    }

    private function root(): static
    {
        return $this->withHeader('Referer', config('app.url'))->actingAs(Admin::firstOrCreate(['email' => 'root@example.com'], ['name' => 'Root', 'password' => 'rootpass123']), 'admin');
    }
}
