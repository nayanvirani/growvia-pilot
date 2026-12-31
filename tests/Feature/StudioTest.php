<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Approvals\Approvals;
use App\Catalog\Stock;
use App\Jobs\RepeatResearch;
use App\Models\Alert;
use App\Models\Approval;
use App\Models\ContentComment;
use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\Store;
use App\Models\User;
use App\Notifications\TextCommented;
use App\Studio\Versions;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Comments and earlier versions of a text, stock that runs out, and research that repeats. */
class StudioTest extends TestCase
{
    use RefreshDatabase;

    private function text($tenant, array $with = []): ContentItem
    {
        return $this->inTenant($tenant, fn () => ContentItem::create($with + ['type' => 'email', 'title' => 'First', 'body' => 'Old text', 'status' => 'draft', 'meta' => ['hashtags' => ['#a'], 'link' => 'https://shop.example']]));
    }

    public function test_every_change_keeps_the_old_wording_and_it_can_come_back(): void
    {
        [$user, $tenant] = $this->workspace();
        $item = $this->text($tenant);
        $api = $this->as($user, $tenant);
        $url = "/api/content/{$item->id}";
        $same = ['title' => 'First', 'body' => 'Old text', 'hashtags' => ['#a'], 'link' => 'https://shop.example'];
        $api->putJson($url, ['scheduled_at' => now()->addDay()->toIso8601String()] + $same)->assertOk()->assertJsonCount(0, 'versions'); // Only the date changed.
        $api->putJson($url, ['title' => 'Second', 'body' => 'New text', 'hashtags' => ['#b']] + $same)->assertOk()->assertJsonCount(1, 'versions')
            ->assertJsonPath('versions.0.title', 'First')->assertJsonPath('versions.0.by', $user->name)->assertJsonPath('versions.0.reason', 'edit');
        $this->inTenant($tenant, fn () => app(Approvals::class)->request($item->fresh()));

        $version = $this->inTenant($tenant, fn () => ContentVersion::sole()->id);
        $api->postJson("{$url}/versions/{$version}/restore")->assertOk()->assertJsonPath('title', 'First')->assertJsonPath('body', 'Old text')->assertJsonPath('meta.hashtags', ['#a'])
            ->assertJsonPath('meta.link', 'https://shop.example')->assertJsonPath('status', 'draft')->assertJsonPath('open_approval', null)->assertJsonPath('versions.0.title', 'Second')->assertJsonPath('versions.0.reason', 'restore');
        $api->postJson("{$url}/rewrite")->assertOk()->assertJsonPath('versions.0.reason', 'rewrite')->assertJsonPath('versions.0.title', 'First');

        $other = $this->text($tenant);
        $api->postJson("/api/content/{$other->id}/versions/{$version}/restore")->assertNotFound();
        $this->inTenant($tenant, fn () => $item->fresh()->update(['status' => 'published']));
        $api->postJson("{$url}/versions/{$version}/restore")->assertUnprocessable();
        $this->inTenant($tenant, function () use ($item) {
            $item = $item->fresh();
            foreach (range(1, 25) as $n) {
                $before = Versions::wording($item);
                $item->update(['body' => "Text {$n}"]);
                Versions::keep($item, $before, 'edit');
            }
            $this->assertSame(20, ContentVersion::where('content_item_id', $item->id)->count());
        });
    }

    public function test_an_old_wording_asks_again_about_what_was_denied(): void
    {
        [$user, $tenant] = $this->workspace();
        $item = $this->inTenant($tenant, function () {
            $store = Store::create(['name' => 'S', 'platform' => 'csv', 'status' => 'connected']);
            $product = Product::create(['store_id' => $store->id, 'external_id' => 'p', 'title' => 'Scarf']);

            return ContentItem::create(['type' => 'email', 'product_id' => $product->id, 'title' => 'T', 'body' => 'Organic wool', 'status' => 'draft', 'questions' => [['text' => 'It is organic', 'answer' => null], ['text' => 'It is wool', 'answer' => null]]]);
        });
        $api = $this->as($user, $tenant);
        $id = $api->putJson("/api/content/{$item->id}", ['title' => 'T', 'body' => 'Wool', 'answers' => [0 => 'no', 1 => 'yes']])->assertOk()->json('versions.0.id');
        $api->postJson("/api/content/{$item->id}/versions/{$id}/restore")->assertOk()->assertJsonPath('questions.0.answer', null)->assertJsonPath('questions.1.answer', 'yes');
        $api->postJson("/api/content/{$item->id}/send")->assertOk();
        $approval = $this->inTenant($tenant, fn () => Approval::where('status', 'pending')->sole()->id);
        $api->postJson("/api/approvals/{$approval}", ['approve' => true])->assertUnprocessable();
    }

    public function test_the_team_talks_about_a_text(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        [$writer, $analyst] = User::factory()->count(2)->create();
        $tenant->users()->attach($writer, ['role' => 'marketer']);
        $tenant->users()->attach($analyst, ['role' => 'analyst']);
        $item = $this->text($tenant, ['created_by' => $writer->id]);
        $url = "/api/content/{$item->id}/comments";

        $id = $this->as($analyst, $tenant)->postJson($url, ['text' => 'Is this price right?'])->assertOk()->assertJsonPath('comments.0.by', $analyst->name)->json('comments.0.id');
        Notification::assertSentTo($writer, TextCommented::class);
        Notification::assertNotSentTo([$owner, $analyst], TextCommented::class);
        $this->as($writer, $tenant)->deleteJson("{$url}/{$id}")->assertForbidden();

        $approval = $this->inTenant($tenant, fn () => app(Approvals::class)->request($item->fresh(), $writer->id));
        $this->as($owner, $tenant)->getJson('/api/approvals')->assertJsonPath('page.data.0.requester.name', $writer->name)->assertJsonPath('page.data.0.content_item.comments_count', 1);
        $this->as($owner, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => false, 'note' => 'Too long'])->assertOk();
        $this->as($owner, $tenant)->getJson('/api/approvals?show=history')->assertJsonPath('page.data.0.reviewer.name', $owner->name);
        $this->as($writer, $tenant)->getJson("/api/content/{$item->id}")->assertJsonPath('comments.1.text', 'Too long')->assertJsonPath('status', 'rejected');

        $tenant->users()->detach($writer); // Somebody who left hears nothing more.
        $this->as($analyst, $tenant)->postJson($url, ['text' => 'Shorter now'])->assertOk();
        Notification::assertSentToTimes($writer, TextCommented::class, 2);
        $this->as($owner, $tenant)->deleteJson("{$url}/{$id}")->assertOk()->assertJsonCount(2, 'comments');
        [$stranger, $theirs] = $this->workspace('Other');
        $this->as($stranger, $theirs)->postJson($url, ['text' => 'Hi'])->assertNotFound();
        $export = $this->as($owner, $tenant)->get('/api/workspace/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('"content_comments":[{', $export);
        $this->inTenant($tenant, function () use ($item) {
            $item->delete();
            $this->assertSame(0, ContentComment::count());
        });
    }

    public function test_products_that_run_out_are_named_once(): void
    {
        [$user, $tenant] = $this->workspace();
        $sell = function (Store $store, string $ref, int $pieces, int $daysAgo, string $status = 'paid') {
            $order = Order::create(['store_id' => $store->id, 'external_id' => uniqid(), 'status' => $status, 'total' => 1, 'currency' => 'INR', 'placed_at' => now()->subDays($daysAgo)]);
            OrderItem::create(['order_id' => $order->id, 'product_ref' => $ref, 'title' => $ref, 'quantity' => $pieces, 'total' => 1]);
        };
        $this->inTenant($tenant, function () use ($sell) {
            [$old, $new] = array_map(fn ($n) => Store::create(['name' => $n, 'platform' => 'shopify', 'domain' => "{$n}.example", 'status' => 'connected']), ['old', 'new']);
            foreach (['fast' => 10, 'slow' => 500, 'rare' => 1, 'gone' => 0, 'refunded' => 1, 'unknown' => null] as $ref => $stock) {
                Product::create(['store_id' => $old->id, 'external_id' => $ref, 'title' => $ref, 'stock' => $stock, 'status' => 'active']);
            }
            Product::create(['store_id' => $new->id, 'external_id' => 'fast', 'title' => 'new shop', 'stock' => 1, 'status' => 'active']);
            foreach (['fast', 'slow', 'gone', 'unknown'] as $ref) {
                $sell($old, $ref, 28, 3);
            }
            $sell($old, 'fast', 5, 40); // Before the four weeks.
            $sell($old, 'rare', 2, 3);
            $sell($old, 'refunded', 28, 3, 'cancelled');
            $sell($new, 'fast', 28, 3);
        });
        $this->as($user, $tenant)->getJson('/api/products/restock')->assertOk()->assertJsonCount(2, 'products')
            ->assertJsonPath('products.0.title', 'gone')->assertJsonPath('products.0.order', 30)
            ->assertJsonPath('products.1.title', 'fast')->assertJsonPath('products.1.left', 10)->assertJsonPath('products.1.order', 20)->assertJsonPath('products.1.units', 28);
        $this->inTenant($tenant, function () {
            $before = Product::where('title', 'fast')->first()->updated_at;
            $this->travel(1)->minutes();
            $this->assertSame(2, Stock::warn());
            $this->assertSame(0, Stock::warn());
            $this->assertEquals($before, Product::where('title', 'fast')->first()->updated_at);
            $this->assertSame(['gone and 1 more product sell fast and may run out within two weeks.'], Alert::where('link', '/products/restock')->pluck('message')->all());
        });
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->getJson('/api/products/restock')->assertJsonCount(0, 'products');
    }

    public function test_research_repeats_each_month_and_says_what_changed(): void
    {
        [$user, $tenant] = $this->workspace();
        $page = fn (string $t) => Http::response("<html><head><title>{$t}</title></head><body><p>".str_repeat("{$t} sells scarves. ", 30).'</p></body></html>', 200, ['Content-Type' => 'text/html']);
        Http::fake(['one.example/*' => $page('One'), 'two.example/*' => $page('Two')]);
        $id = $this->as($user, $tenant)->postJson('/api/research', ['question' => 'What do others offer?', 'category' => 'Scarves', 'country' => 'Germany', 'urls' => ['https://one.example/a']])->assertCreated()->json('id');
        $this->as($user, $tenant)->getJson("/api/research/{$id}")->assertJsonPath('changes', null);
        $this->as($user, $tenant)->putJson("/api/research/{$id}/repeat", ['on' => true])->assertOk();

        Queue::fake();
        $this->artisan('growvia:tick')->assertSuccessful();
        Queue::assertNotPushed(RepeatResearch::class);
        $this->inTenant($tenant, fn () => ResearchProject::findOrFail($id)->update(['repeat_at' => now()->subMinute()]));
        $this->artisan('growvia:tick')->assertSuccessful();
        $this->artisan('growvia:tick')->assertSuccessful();
        Queue::assertPushed(RepeatResearch::class, 1);

        $this->inTenant($tenant, function () use ($id) {
            $p = ResearchProject::findOrFail($id);
            $this->assertTrue($p->repeat_at->gt(now()->addDays(25)));
            $this->assertStringContainsString('last_time', app(Prompts::class)->research('q', 'c', 'IN', [], $p->findings)->prompt);
            $this->assertStringNotContainsString('last_time', app(Prompts::class)->research('q', 'c', 'IN', [])->prompt);
            $p->update(['source_urls' => ['https://two.example/b']]);
        });
        (new RepeatResearch($id, $tenant->id))->handle(app(TenantContext::class));
        $this->as($user, $tenant)->getJson("/api/research/{$id}")->assertJsonPath('changes.items', [])->assertJsonPath('changes.new_pages', ['Two'])->assertJsonPath('changes.gone_pages', ['One']);
        $this->assertSame(1, $this->inTenant($tenant, fn () => Alert::where('link', "/research/{$id}")->count()));

        $this->inTenant($tenant, fn () => array_map(fn ($n) => ResearchProject::create(['title' => "R{$n}", 'category' => 'c', 'country' => 'IN', 'repeat_at' => now()->addMonth()]), range(1, 4)));
        $sixth = $this->inTenant($tenant, fn () => ResearchProject::create(['title' => 'R', 'category' => 'c', 'country' => 'IN'])->id);
        $this->as($user, $tenant)->putJson("/api/research/{$sixth}/repeat", ['on' => true])->assertUnprocessable();
        $this->as($user, $tenant)->putJson("/api/research/{$id}/repeat", ['on' => false])->assertOk()->assertJsonPath('repeat_at', null);
    }
}
