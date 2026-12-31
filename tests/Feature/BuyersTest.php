<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Models\ChannelAccount;
use App\Models\Integration;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BuyersTest extends TestCase
{
    use RefreshDatabase;

    public function test_habits_need_enough_orders_and_never_name_small_groups(): void
    {
        $this->travelTo('2026-06-20 12:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'Asia/Kolkata']);
        $store = $this->inTenant($tenant, function () {
            $store = Store::create(['platform' => 'woocommerce', 'name' => 'S', 'status' => 'connected']);
            foreach (['1' => 'Bowl', '2' => 'Spoon', '3' => 'Vase'] as $id => $title) {
                Product::create(['store_id' => $store->id, 'external_id' => (string) $id, 'title' => $title]);
            }

            return $store;
        });
        // Sunday 20:00 UTC is already Monday 01:30 in India.
        $order = fn (int $i, string $at, ?string $country, array $refs, string $status = 'completed') => ['external_id' => "o{$i}", 'total' => $i === 1 ? 90000 : 500, 'currency' => 'INR', 'status' => $status, 'placed_at' => $at, 'country' => $country,
            'lines' => array_map(fn ($r) => ['product_ref' => $r, 'title' => 'X', 'quantity' => 1, 'total' => 100], $refs)];
        $save = fn (array $orders) => $this->inTenant($tenant, fn () => app(Catalog::class)->saveOrders($store, $orders, true));
        $save(array_map(fn ($i) => $order($i, '2026-06-07T20:00:00Z', $i <= 20 ? 'in' : 'DE', $i <= 4 ? ['2', '1'] : ['1']), range(1, 29)));
        $this->as($user, $tenant)->getJson('/api/analytics/buyers')->assertOk()->assertJsonPath('orders', 29)->assertJsonMissingPath('countries');

        $save([$order(30, '2026-06-10T07:00:00Z', 'FR', ['3', '1']), $order(31, '2026-06-10T07:00:00Z', 'not a country', ['3']), $order(32, '2026-06-10T07:00:00Z', 'US', ['1', '2'], 'refunded')]);
        $data = $this->as($user, $tenant)->getJson('/api/analytics/buyers')->assertOk()->json();
        $this->assertSame([31, [29, 0, 2, 0, 0, 0, 0], [29, 0, 2, 0], 0, 0], [$data['orders'], $data['weekdays'], $data['parts'], $data['best_day'], $data['best_part']]);
        $this->assertSame(['known' => 30, 'list' => [['code' => 'IN', 'orders' => 20], ['code' => 'DE', 'orders' => 9]], 'other' => 1], $data['countries']);
        $this->assertEquals(500, $data['value']['middle']);
        $this->assertSame([31, 5], [$data['with_lines'], $data['several']]);
        $this->assertSame([['Bowl', 'Spoon', 4]], array_map(fn ($p) => [$p['a']['title'], $p['b']['title'], $p['orders']], $data['pairs']));

        // A later answer without the field keeps what is known.
        $save([array_diff_key($order(2, '2026-06-07T20:00:00Z', null, ['1']), ['country' => 1])]);
        $this->assertSame('IN', $this->inTenant($tenant, fn () => Order::where('external_id', 'o2')->value('country')));
    }

    public function test_connections_show_which_permission_is_missing(): void
    {
        [$user, $tenant] = $this->workspace();
        config(['growvia.meta' => ['enabled' => true, 'client_id' => 'm', 'client_secret' => 's'] + config('growvia.meta')]);
        $url = $this->as($user, $tenant)->postJson('/api/connect/meta/start')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('rerequest', $query['auth_type']);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'tok', 'expires_in' => 5000]), '*/me/permissions*' => Http::response(['data' => [['permission' => 'pages_show_list', 'status' => 'granted'], ['permission' => 'pages_manage_posts', 'status' => 'declined'], ['permission' => 'pages_read_engagement', 'status' => 'granted'], ['permission' => 'ads_read', 'status' => 'granted']]]),
            '*/me/accounts*' => Http::response(['data' => []]), '*/me/adaccounts*' => Http::response(['data' => []]), '*/me*' => Http::response(['id' => '7', 'name' => 'Me']),
        ]);
        $this->as($user, $tenant)->get("/integrations/meta/callback?code=c&state={$query['state']}")->assertRedirect();
        $this->inTenant($tenant, function () {
            $this->assertSame(['pages_show_list', 'pages_read_engagement', 'ads_read'], ChannelAccount::firstOrFail()->scopes);
            foreach (['shopify' => ['write_products', 'read_orders'], 'etsy' => ['listings_r']] as $platform => $scopes) {
                $store = Store::create(['platform' => $platform, 'name' => $platform, 'status' => 'connected']);
                Integration::create(['store_id' => $store->id, 'uuid' => (string) str()->uuid(), 'credentials' => [], 'scopes' => $scopes]);
            }
        });
        $data = $this->as($user, $tenant)->getJson('/api/connect')->assertOk()->assertJsonMissingPath('channels.0.scopes')->json();
        $this->assertSame(['Publish an approved post'], array_column(array_filter($data['channels'][0]['allowed'], fn ($a) => ! $a['ok']), 'name'));
        $stores = array_column($data['stores'], 'allowed', 'platform');
        // The right to change products includes reading them. Etsy does not tell, so nothing is claimed.
        $this->assertSame([[true, true, true], null], [array_column($stores['shopify'], 'ok'), $stores['etsy']]);
    }
}
