<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\Suppression;
use App\Notifications\WeeklyReport;
use App\Stores\AlibabaConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ChannelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['etsy', 'alibaba', 'meta', 'google', 'pinterest', 'mailchimp'] as $p) {
            config(["growvia.{$p}.enabled" => true, "growvia.{$p}.client_id" => "{$p}-id", "growvia.{$p}.client_secret" => "{$p}-secret"]);
        }
        config(['growvia.directory' => ['enabled' => true, 'endpoint' => 'https://overpass.example/api/interpreter']]);
    }

    private function connect($user, $tenant, string $provider)
    {
        $url = $this->as($user, $tenant)->postJson("/api/connect/{$provider}/start")->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->as($user, $tenant)->get("/integrations/{$provider}/callback?code=abc&state={$query['state']}")->assertRedirect("/connect/{$provider}?connected=1");
        // The state works once.
        $this->as($user, $tenant)->get("/integrations/{$provider}/callback?code=abc&state={$query['state']}")->assertRedirectContains('error=');

        return $query;
    }

    private function channel($tenant, string $provider, array $options, array $credentials = []): ChannelAccount
    {
        return $this->inTenant($tenant, fn () => ChannelAccount::create(['provider' => $provider, 'external_id' => 'x', 'name' => 'Acct', 'credentials' => $credentials + ['access_token' => 'tok'], 'options' => $options, 'selected' => []]));
    }

    public function test_unavailable_providers_cannot_be_connected(): void
    {
        [$user, $tenant] = $this->workspace();
        config(['growvia.meta.enabled' => false]);
        $this->as($user, $tenant)->postJson('/api/connect/meta/start')->assertUnprocessable();
        [$reader, $t] = $this->workspace(role: 'marketer');
        $this->as($reader, $t)->postJson('/api/connect/etsy/start')->assertForbidden();
    }

    public function test_etsy_connects_syncs_and_publishes(): void
    {
        [$user, $tenant] = $this->workspace();
        $money = ['amount' => 2550, 'divisor' => 100, 'currency_code' => 'EUR'];
        Http::fake([
            'api.etsy.com/v3/public/oauth/token' => Http::response(['access_token' => '9.tok', 'refresh_token' => '9.ref', 'expires_in' => 3600]),
            '*/users/me' => Http::response(['user_id' => 9, 'shop_id' => 77]),
            '*/shops/77/listings?*' => Http::response(['count' => 1, 'results' => [['listing_id' => 5, 'title' => 'Mug &amp; cup', 'description' => 'D', 'price' => $money, 'quantity' => 3, 'url' => 'https://etsy.com/l/5', 'images' => [['url_fullxfull' => 'https://i.etsy/1.jpg']], 'tags' => ['mug']]]]),
            '*/shops/77/receipts*' => Http::response(['count' => 1, 'results' => [['receipt_id' => 8, 'grandtotal' => $money, 'status' => 'Paid', 'created_timestamp' => now()->getTimestamp(), 'name' => 'Buyer Name', 'transactions' => [['listing_id' => 5, 'title' => 'Mug &amp; cup', 'quantity' => 2, 'price' => ['amount' => 1275, 'divisor' => 100, 'currency_code' => 'EUR']]]]]]),
            '*/shops/77/listings/5' => Http::response([]),
            '*/application/listings/5' => Http::response(['title' => 'Mug &amp; cup', 'description' => 'D']),
            '*/shops/77' => Http::response(['shop_id' => 77, 'shop_name' => 'Clay', 'currency_code' => 'EUR']),
        ]);
        $query = $this->connect($user, $tenant, 'etsy');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/token') && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'etsy-id:etsy-secret') && $r->hasHeader('Authorization', 'Bearer 9.tok'));

        $this->inTenant($tenant, function () {
            $product = Product::firstOrFail();
            $this->assertSame(['Mug & cup', '25.50', 3], [$product->title, (string) $product->price, $product->stock]);
            $this->assertSame('25.50', (string) Order::firstOrFail()->total);
            $this->assertSame(['5', 'Mug & cup', 2, '25.50'], array_values(OrderItem::sole()->only(['product_ref', 'title', 'quantity', 'total'])));
            $this->assertStringNotContainsString('9.tok', Integration::first()->getRawOriginal('credentials'));
        });

        // An expired token is refreshed before the listing is changed.
        $this->inTenant($tenant, fn () => Integration::first()->update(['expires_at' => now()->subMinute()]));
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'listing', 'title' => 'New mug', 'body' => 'Text', 'product_id' => Product::first()->id]));
        $this->approve($user, $tenant, $item);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r['title'] === 'New mug');
        Http::assertSent(fn (Request $r) => ($r->data()['grant_type'] ?? '') === 'refresh_token');
        $this->assertSame('published', $this->statusOf($tenant, $item));
    }

    public function test_alibaba_signs_requests_and_reads_products(): void
    {
        // Path first, then names and values in order; empty values are left out.
        $this->assertSame(strtoupper(hash_hmac('sha256', '/a/ba1b2', 's')), AlibabaConnector::sign('/a/b', ['b' => '2', 'a' => '1', 'c' => ''], 's'));
        [$user, $tenant] = $this->workspace();
        Http::fake([
            '*/rest/auth/token/create*' => Http::response(['code' => '0', 'access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => '86400', 'account_id' => '55']),
            '*/product/search/v2*' => Http::response(['code' => '0', 'success' => true, 'page' => ['total_page' => 1], 'product_info' => [['basic_info' => ['product_id' => 1601, 'title' => 'Bulk towel', 'description' => '<p>Soft</p>', 'status' => 'online'], 'trade_info' => ['inventory' => 1000, 'price' => ['currency' => 'USD', 'range_price' => ['min_price' => '10', 'max_price' => '20']]]]]]),
        ]);
        $this->connect($user, $tenant, 'alibaba');
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'search/v2')) {
                return false;
            }
            parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);
            $sign = $q['sign'];
            unset($q['sign']);

            return $sign === AlibabaConnector::sign('/alibaba/icbu/product/search/v2', $q + $r->data(), 'alibaba-secret') && $q['access_token'] === 'at';
        });
        $this->inTenant($tenant, fn () => $this->assertSame(['Bulk towel', 'Soft', '10.00', 'USD'], [($p = Product::firstOrFail())->title, $p->description, (string) $p->price, $p->currency]));

        // Orders are not offered, so no order sync is started. A switched-off platform does not sync at all.
        $this->inTenant($tenant, fn () => $this->assertSame(['products'], Store::first()->syncRuns()->pluck('resource')->all()));
        config(['growvia.alibaba.enabled' => false]);
        $store = $this->inTenant($tenant, fn () => Store::first());
        $this->as($user, $tenant)->postJson("/api/connect/stores/{$store->id}/sync")->assertExactJson([]);
    }

    public function test_meta_post_needs_approval_and_happens_once(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->channel($tenant, 'meta', ['publish' => [['id' => '10', 'name' => 'My Page']]]);
        Http::fake(['graph.facebook.com/*/me/accounts*' => Http::response(['data' => [['id' => '10', 'access_token' => 'page-tok']]]), 'graph.facebook.com/*/10/feed' => Http::response(['id' => '10_99'])]);
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'T', 'body' => 'Hello', 'meta' => ['hashtags' => ['#a']]]));
        $this->as($user, $tenant)->putJson("/api/content/{$item->id}", $this->place($item, ['account_id' => $account->id, 'target' => '11']))->assertUnprocessable();
        $this->as($user, $tenant)->putJson("/api/content/{$item->id}", $this->place($item, ['account_id' => $account->id, 'target' => '10', 'link' => 'https://shop.example']))->assertOk();
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/send")->assertOk();
        Http::assertNothingSent();

        $approval = $this->inTenant($tenant, fn () => Approval::firstOrFail());
        $this->assertSame(['publish_channel', "Hello\n\n#a", 'My Page'], [$approval->action_type, $approval->payload['body'], $approval->payload['target_name']]);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => true])->assertOk();
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => true])->assertUnprocessable();
        $posts = Http::recorded(fn (Request $r) => str_contains($r->url(), '/10/feed'))->values();
        $this->assertCount(1, $posts);
        $this->assertSame([hash_hmac('sha256', 'page-tok', 'meta-secret'), "Hello\n\n#a"], [$posts[0][0]['appsecret_proof'], $posts[0][0]['message']]);
        $this->as($user, $tenant)->getJson("/api/content/{$item->id}")->assertJsonPath('status', 'published')->assertJsonPath('external_url', 'https://www.facebook.com/10_99');
    }

    public function test_scheduled_pin_waits_and_an_edit_stops_it(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->channel($tenant, 'pinterest', ['publish' => [['id' => '7', 'name' => 'Board']]]);
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '321'], 201)]);
        $make = function () use ($user, $tenant, $account) {
            $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'T', 'body' => 'B']));
            $to = ['account_id' => $account->id, 'target' => '7', 'publish_at' => now()->addHours(2)->toIso8601String()];
            $this->as($user, $tenant)->putJson("/api/content/{$item->id}", $this->place($item, $to))->assertUnprocessable(); // No image.
            $this->as($user, $tenant)->putJson("/api/content/{$item->id}", $this->place($item, $to + ['image_url' => 'https://shop.example/a.jpg']))->assertOk();
            $this->approve($user, $tenant, $item);
            $this->assertSame('scheduled', $this->statusOf($tenant, $item));

            return $item;
        };
        $kept = $make();
        $edited = $make();
        $this->artisan('growvia:tick');
        Http::assertNothingSent();
        $this->as($user, $tenant)->putJson("/api/content/{$edited->id}", ['title' => 'Changed', 'body' => 'B'])->assertOk();
        $this->travel(3)->hours();
        $this->artisan('growvia:tick');
        $this->artisan('growvia:tick');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['board_id'] === '7' && $r['media_source']['url'] === 'https://shop.example/a.jpg');
        $this->assertSame(['published', 'draft'], [$this->statusOf($tenant, $kept), $this->statusOf($tenant, $edited)]);
    }

    public function test_a_long_missed_schedule_is_not_published_late(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->channel($tenant, 'pinterest', ['publish' => [['id' => '7', 'name' => 'Board']]]);
        Http::fake();
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'T', 'body' => 'B']));
        $this->as($user, $tenant)->putJson("/api/content/{$item->id}", $this->place($item, ['account_id' => $account->id, 'target' => '7', 'image_url' => 'https://a.example/a.jpg', 'publish_at' => now()->addHour()->toIso8601String()]))->assertOk();
        $this->approve($user, $tenant, $item);
        $this->travel(3)->days();
        $this->artisan('growvia:tick');
        Http::assertNothingSent();
        $this->assertSame('failed', $this->inTenant($tenant, fn () => Approval::first()->status));
    }

    public function test_mailchimp_sends_only_ready_campaigns_and_only_email(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->channel($tenant, 'mailchimp', ['publish' => [['id' => 'L1', 'name' => 'News', 'from_name' => 'Shop', 'reply_to' => 'a@shop.example']]], ['dc' => 'us8']);
        $ready = false;
        Http::fake(['us8.api.mailchimp.com/3.0/campaigns' => Http::response(['id' => 'c1', 'archive_url' => 'https://mc/1']), '*/campaigns/c1/content' => Http::response([]), '*/campaigns/c1/send-checklist' => function () use (&$ready) {
            return Http::response(['is_ready' => $ready, 'items' => [['type' => 'error', 'details' => 'Audience is empty.']]]);
        }, '*/campaigns/c1/actions/send' => Http::response('', 204)]);
        $social = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'T']));
        $this->as($user, $tenant)->putJson("/api/content/{$social->id}", $this->place($social, ['account_id' => $account->id, 'target' => 'L1']))->assertUnprocessable();
        $mail = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'email', 'title' => 'Hi', 'body' => '<b>x</b>']));
        $this->as($user, $tenant)->putJson("/api/content/{$mail->id}", $this->place($mail, ['account_id' => $account->id, 'target' => 'L1']))->assertOk();
        $this->approve($user, $tenant, $mail);
        $approval = $this->inTenant($tenant, fn () => Approval::first());
        $this->assertSame('failed', $approval->status);
        $this->assertStringContainsString('Audience is empty', $approval->error);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/send'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r['html'], '&lt;b&gt;x') && str_contains($r['html'], '*|UNSUB|*'));

        $ready = true;
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/retry")->assertSuccessful();
        $this->assertSame('published', $this->statusOf($tenant, $mail));
    }

    public function test_google_results_are_read_and_matched_to_campaigns(): void
    {
        config(['growvia.google.ads' => true]);
        [$user, $tenant] = $this->workspace();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g', 'refresh_token' => 'r', 'expires_in' => 3600]),
            'openidconnect.googleapis.com/*' => Http::response(['sub' => '1', 'email' => 'm@example.com']),
            'analyticsadmin.googleapis.com/*' => Http::response(['accountSummaries' => [['displayName' => 'A', 'propertySummaries' => [['property' => 'properties/5', 'displayName' => 'Site']]]]]),
            '*customers:listAccessibleCustomers' => Http::response(['resourceNames' => ['customers/123']]),
            'analyticsdata.googleapis.com/*' => Http::response(['metadata' => ['currencyCode' => 'INR'], 'rows' => [
                ['dimensionValues' => [['value' => 'Diwali']], 'metricValues' => [['value' => '40'], ['value' => '3'], ['value' => '1200.5']]], ['dimensionValues' => [['value' => '(not set)']], 'metricValues' => [['value' => '9'], ['value' => '0'], ['value' => '0']]],
            ]]),
            '*googleAds:searchStream' => Http::response([['results' => [['campaign' => ['name' => 'diwali'], 'customer' => ['currencyCode' => 'INR'], 'metrics' => ['impressions' => '100', 'clicks' => '7', 'costMicros' => '2500000', 'conversions' => 1]]]]]),
        ]);
        $this->connect($user, $tenant, 'google');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'customers/123/googleAds:searchStream') && ! $r->hasHeader('developer-token'));
        $id = $this->as($user, $tenant)->postJson('/api/campaigns', ['name' => 'Festival push', 'channel' => 'Google Ads', 'objective' => 'o', 'utm' => ['campaign' => 'diwali']])->json('id');
        $results = $this->as($user, $tenant)->getJson("/api/campaigns/{$id}")->assertOk()->json('results');
        $this->assertEqualsCanonicalizing(['google_analytics', 'google_ads'], array_column($results, 'source'));
        $this->assertSame(2, $this->inTenant($tenant, fn () => CampaignMetric::count()));
    }

    public function test_a_revoked_channel_asks_to_reconnect_and_is_hidden_from_other_tenants(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->channel($tenant, 'meta', []);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Bad token']], 401)]);
        $this->as($user, $tenant)->postJson("/api/connect/channels/{$account->id}/refresh")->assertOk()->assertJsonPath('status', 'needs_reconnect')->assertDontSee('tok"');
        [$other, $theirs] = $this->workspace();
        $this->as($other, $theirs)->getJson('/api/connect')->assertJsonCount(0, 'channels');
        $this->as($other, $theirs)->deleteJson("/api/connect/channels/{$account->id}")->assertNotFound();
        $this->as($other, $theirs)->putJson("/api/connect/channels/{$account->id}", ['selected' => ['ads' => 'x']])->assertNotFound();
    }

    public function test_directory_search_keeps_sources_and_respects_do_not_contact(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->inTenant($tenant, fn () => Suppression::create(['dedupe_key' => 'blocked.example']));
        Http::fake(['overpass.example/*' => Http::response(['elements' => [
            ['type' => 'node', 'id' => 1, 'tags' => ['name' => 'Laden', 'website' => 'https://www.laden.example', 'phone' => '+49 1']],
            ['type' => 'way', 'id' => 2, 'tags' => ['name' => 'Blocked', 'website' => 'https://blocked.example']],
        ]])]);
        $found = $this->as($user, $tenant)->postJson('/api/leads/search', ['category' => 'gift', 'country_code' => 'DE', 'country' => 'Germany', 'city' => 'Ber"lin'])->assertOk()->assertJsonCount(1, 'results')->json();
        Http::assertSent(fn (Request $r) => str_contains($r['data'], 'nwr["shop"="gift"]["name"]') && str_contains($r['data'], '"name"="Ber\"lin"'));
        $this->as($user, $tenant)->postJson('/api/leads/save', ['search' => $found['search'], 'ids' => ['node/1', 'way/2']])->assertOk()->assertJsonPath('saved', 1);
        $lead = $this->inTenant($tenant, fn () => Lead::with('sources')->firstOrFail());
        $this->assertSame(['laden.example', 'https://www.openstreetmap.org/node/1'], [$lead->dedupe_key, $lead->sources[0]->source_url]);

        [$other, $theirs] = $this->workspace();
        $this->as($other, $theirs)->postJson('/api/leads/save', ['search' => $found['search'], 'ids' => ['node/1']])->assertUnprocessable();
    }

    public function test_weekly_report_is_mailed_once_when_switched_on(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace();
        $tenant->update(['onboarded_at' => now(), 'weekly_report' => false]);
        $this->travelTo(now()->next('Monday')->setTime(6, 0));
        $this->artisan('growvia:tick');
        Notification::assertNotSentTo($user, WeeklyReport::class);
        $this->as($user, $tenant)->patchJson('/api/workspace', ['weekly_report' => true])->assertOk();
        $this->artisan('growvia:tick');
        $this->artisan('growvia:tick');
        Notification::assertSentToTimes($user, WeeklyReport::class, 1);
    }

    /** The editor saves the text, the time and the place together. */
    private function place(ContentItem $item, array $to): array
    {
        return array_filter(['title' => $item->title, 'body' => $item->body, 'hashtags' => $item->meta['hashtags'] ?? null, 'link' => $to['link'] ?? null, 'image_url' => $to['image_url'] ?? null, 'scheduled_at' => $to['publish_at'] ?? null, 'destination' => array_intersect_key($to, ['account_id' => 1, 'target' => 1])]);
    }

    private function statusOf($tenant, ContentItem $item): string
    {
        return $this->inTenant($tenant, fn () => ContentItem::findOrFail($item->id)->status);
    }

    private function approve($user, $tenant, ContentItem $item): void
    {
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/send")->assertOk();
        $id = $this->inTenant($tenant, fn () => Approval::where('content_item_id', $item->id)->latest('id')->first()->id);
        $this->as($user, $tenant)->postJson("/api/approvals/{$id}", ['approve' => true])->assertOk();
    }
}
