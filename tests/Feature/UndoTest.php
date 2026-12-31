<?php

namespace Tests\Feature;

use App\Approvals\Approvals;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Notifications\ApprovalsWaiting;
use App\Stores\Stores;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Undoing a published listing, writing many listings at once and the reminder for waiting approvals. */
class UndoTest extends TestCase
{
    use RefreshDatabase;

    private const HTML = '<p>Soft <strong>cotton</strong> &amp; wool.</p><ul><li>Warm</li></ul>';

    /** What the simulated shop holds. */
    private array $shop = ['name' => 'Old scarf', 'description' => self::HTML];

    private int $broken = 0;

    private function shop($tenant): Product
    {
        Http::fake(function (Request $r) {
            if ($r->method() === 'PUT') {
                $this->shop = array_intersect_key($r->data(), $this->shop) + $this->shop;
                if ($this->broken-- > 0) {
                    return Http::response([], 500); // The change arrived, but the answer was lost.
                }
            }

            return Http::response(['id' => 9] + $this->shop);
        });

        return $this->inTenant($tenant, function () {
            $store = app(Stores::class)->connect('woocommerce', 'Shop', 'https://shop.example', ['credentials' => ['consumer_key' => 'ck', 'consumer_secret' => 'cs']]);

            return Product::create(['store_id' => $store->id, 'external_id' => '9', 'title' => 'Old scarf', 'description' => 'Soft cotton & wool. Warm']);
        });
    }

    private function publish($user, $tenant, Product $product, string $title = 'New scarf'): Approval
    {
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'listing', 'title' => $title, 'body' => "Line one & more\n\nLine <two>", 'product_id' => $product->id]));
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/send")->assertOk();
        $approval = $this->inTenant($tenant, fn () => Approval::where('content_item_id', $item->id)->sole());
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => true])->assertOk();

        return $this->fresh($tenant, $approval);
    }

    private function fresh($tenant, Approval $approval): Approval
    {
        return $this->inTenant($tenant, fn () => $approval->fresh('contentItem'));
    }

    public function test_undo_puts_back_the_exact_text_of_the_shop(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $approval = $this->publish($user, $tenant, $product);
        $this->assertSame('New scarf', $this->shop['name']);
        $this->as($user, $tenant)->getJson('/api/approvals?show=history')->assertJsonPath('page.data.0.can_undo', true)->assertJsonMissingPath('page.data.0.original');
        $this->as($user, $tenant)->getJson("/api/products/{$product->id}")->assertJsonPath('last_change.id', $approval->id)->assertJsonPath('last_change.can_undo', true);

        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertSuccessful();
        $this->assertSame(['name' => 'Old scarf', 'description' => self::HTML], $this->shop);
        $approval = $this->fresh($tenant, $approval);
        $this->assertNotNull($approval->undone_at);
        $this->assertSame(['draft', null], [$approval->contentItem->status, $approval->contentItem->published_at]);
        $this->assertSame('Old scarf', $this->inTenant($tenant, fn () => $product->fresh()->title));
        $this->as($user, $tenant)->getJson("/api/products/{$product->id}")->assertJsonPath('last_change', null);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertUnprocessable();
    }

    public function test_undo_never_overwrites_a_newer_text(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $first = $this->publish($user, $tenant, $product);
        $second = $this->publish($user, $tenant, $product, 'Newest scarf');
        $this->as($user, $tenant)->postJson("/api/approvals/{$first->id}/undo")->assertUnprocessable();

        $this->shop['name'] = 'Changed by hand';
        $this->as($user, $tenant)->postJson("/api/approvals/{$second->id}/undo")->assertSuccessful();
        $this->assertSame('Changed by hand', $this->shop['name']);
        $undo = $this->inTenant($tenant, fn () => Approval::where('action_type', 'restore_product')->sole());
        $this->assertSame('failed', $undo->status);
        $this->assertStringContainsString('changed in your store', $undo->error);
        $this->assertTrue($this->fresh($tenant, $second)->can_undo);
        $this->as($user, $tenant)->postJson("/api/approvals/{$undo->id}/retry")->assertUnprocessable();

        // Newest first, then the one before it.
        $this->shop['name'] = 'Newest scarf';
        $this->as($user, $tenant)->postJson("/api/approvals/{$second->id}/undo")->assertSuccessful();
        $this->assertSame('New scarf', $this->shop['name']);
        $this->as($user, $tenant)->postJson("/api/approvals/{$first->id}/undo")->assertSuccessful();
        $this->assertSame(['name' => 'Old scarf', 'description' => self::HTML], $this->shop);
    }

    public function test_publishing_never_overwrites_a_newer_text_without_asking(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $this->shop['description'] = '<p>The owner wrote this today.</p>'; // Not in our copy yet.
        $approval = $this->publish($user, $tenant, $product);
        $this->assertSame('failed', $approval->status);
        $this->assertStringContainsString('nothing was replaced', $approval->error);
        $this->assertSame(['name' => 'Old scarf', 'description' => '<p>The owner wrote this today.</p>'], $this->shop);
        $this->assertSame('The owner wrote this today.', $approval->payload['before']['description']);

        // The person has read it now and decides.
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/retry")->assertSuccessful();
        $this->assertSame(['executed', 'New scarf'], [$this->fresh($tenant, $approval)->status, $this->shop['name']]);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertSuccessful();
        $this->assertSame('<p>The owner wrote this today.</p>', $this->shop['description']);
    }

    public function test_short_codes_of_wordpress_are_not_a_change(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $raw = '<p>Soft cotton.</p>[size_table id="4"]';
        $this->inTenant($tenant, fn () => $product->update(['description' => 'Soft cotton. Small 40 cm, large 60 cm']));
        Http::swap(new Factory);
        Http::fake(fn (Request $r) => Http::response(['id' => 9, 'name' => 'Old scarf', 'description' => str_contains($r->url(), 'context=edit') ? $raw : '<p>Soft cotton.</p><table>Small 40 cm, large 60 cm</table>']));
        $approval = $this->publish($user, $tenant, $product);
        $this->assertSame('executed', $approval->status, (string) $approval->error);
        $this->assertSame($raw, $approval->original['description']);
    }

    public function test_a_newer_text_for_google_counts_too(): void
    {
        [, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $approval = new Approval(['action_type' => 'publish_product', 'payload' => ['before' => ['title' => 'A', 'meta_title' => 'Old'], 'changes' => ['title' => 'B', 'meta_title' => 'New']]]);
            $differs = fn (array $now) => (new \ReflectionMethod(Approvals::class, 'differs'))->invoke(app(Approvals::class), $now, $approval);
            $this->assertFalse($differs(['title' => 'A', 'meta_title' => 'Old']));
            $this->assertFalse($differs(['title' => 'A', 'meta_title' => '']));
            $this->assertTrue($differs(['title' => 'A', 'meta_title' => 'Written by the owner']));
        });
    }

    public function test_the_original_survives_lost_answers(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $this->broken = 1;
        $approval = $this->publish($user, $tenant, $product);
        $this->assertSame(['failed', 'New scarf'], [$approval->status, $this->shop['name']]);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/retry")->assertOk();
        $this->assertSame(self::HTML, $this->fresh($tenant, $approval)->original['description']);

        $this->broken = 1;
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertSuccessful();
        $this->assertTrue($this->fresh($tenant, $approval)->can_undo);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertSuccessful();
        $this->assertNotNull($this->fresh($tenant, $approval)->undone_at);
        $this->assertSame(['name' => 'Old scarf', 'description' => self::HTML], $this->shop);
    }

    public function test_only_reviewers_of_the_workspace_can_undo(): void
    {
        [$user, $tenant] = $this->workspace();
        $approval = $this->publish($user, $tenant, $this->shop($tenant));
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->postJson("/api/approvals/{$approval->id}/undo")->assertNotFound();
        $tenant->users()->attach($other, ['role' => 'marketer']);
        $this->as($other, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertForbidden();
        $this->assertSame('New scarf', $this->shop['name']);
    }

    public function test_shopify_gets_its_formatting_and_google_texts_back(): void
    {
        [$user, $tenant] = $this->workspace();
        $now = ['title' => 'Old', 'descriptionHtml' => self::HTML, 'seo' => ['title' => null, 'description' => 'Old seo']];
        $sent = [];
        Http::fake(function (Request $r) use (&$now, &$sent) {
            if (str_contains($r['query'] ?? '', 'mutation')) {
                $sent[] = $p = ((array) $r['variables'])['product'];
                $now = array_intersect_key($p, $now) + $now;

                return Http::response(['data' => ['productUpdate' => ['userErrors' => []]]]);
            }

            return Http::response(['data' => ['product' => $now]]);
        });
        config(['growvia.shopify.enabled' => true, 'growvia.shopify.client_id' => 'i', 'growvia.shopify.client_secret' => 's']);
        $product = $this->inTenant($tenant, function () {
            $store = app(Stores::class)->connect('shopify', 'Shop', 'a.myshopify.com', ['credentials' => ['access_token' => 't']]);

            return Product::create(['store_id' => $store->id, 'external_id' => 'gid://shopify/Product/1', 'title' => 'Old', 'meta_description' => 'Old seo', 'description' => 'Soft cotton & wool. Warm']);
        });
        $approval = $this->publish($user, $tenant, $product);
        $this->assertSame('executed', $approval->status, (string) $approval->error);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/undo")->assertSuccessful();
        $this->assertSame(['id' => 'gid://shopify/Product/1', 'title' => 'Old', 'descriptionHtml' => self::HTML, 'seo' => ['title' => '', 'description' => 'Old seo']], end($sent));
    }

    public function test_many_products_are_written_in_the_background(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->shop($tenant);
        $ids = $this->inTenant($tenant, fn () => collect(range(1, 6))->map(fn ($n) => Product::create(['store_id' => $product->store_id, 'external_id' => "x{$n}", 'title' => "Scarf {$n}", 'score' => 95])->id)->all());
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->postJson('/api/products/improve', ['ids' => $ids])->assertNotFound();
        $this->as($user, $tenant)->postJson('/api/products/improve', ['ids' => range(1, 26)])->assertUnprocessable();

        $run = $this->as($user, $tenant)->postJson('/api/products/improve', ['ids' => $ids])->assertCreated()->json('id');
        $run = $this->inTenant($tenant, fn () => AgentRun::find($run));
        $this->assertSame(['done', 2], [$run->status, count($run->steps)]);
        $this->assertEqualsCanonicalizing($ids, $this->inTenant($tenant, fn () => ContentItem::where('type', 'listing')->pluck('product_id')->all()));
        $this->assertSame(6, $this->inTenant($tenant, fn () => Approval::where('status', 'pending')->count()));
        $this->assertStringContainsString('The old texts score higher', $run->steps[0]['note']);

        // One new product next to one that already has a draft: the result says so.
        $run = $this->as($user, $tenant)->postJson('/api/products/improve', ['ids' => [$product->id, $ids[0]]])->assertCreated()->json('id');
        $this->assertStringContainsString('1 left out: they already have', $this->inTenant($tenant, fn () => AgentRun::find($run)->steps[0]['note']));
        $tenant->users()->attach($other, ['role' => 'analyst']);
        $this->as($other, $tenant)->postJson('/api/products/improve', ['ids' => $ids])->assertForbidden();
    }

    public function test_waiting_approvals_are_mentioned_once_and_in_the_daytime(): void
    {
        Notification::fake();
        $this->travelTo('2027-01-05 11:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'UTC']);
        $ask = fn () => $this->inTenant($tenant, fn () => Approval::create(['action_type' => 'approve_content', 'title' => 'Winter post', 'payload' => []]));
        $sent = function (int $times) use ($user) {
            $this->artisan('growvia:tick', ['--sync' => true])->assertSuccessful();
            Notification::assertSentToTimes($user, ApprovalsWaiting::class, $times);
        };
        $ask();
        $sent(0); // Too new.
        $this->travelTo('2027-01-06 20:00:00');
        $sent(0); // Too late in the day.
        $this->travelTo('2027-01-07 09:30:00');
        $sent(1);
        $this->assertStringContainsString('Winter post', (string) (new ApprovalsWaiting('Shop', 1, ['Winter post']))->toMail($user)->render());
        $this->travelTo('2027-01-12 10:00:00');
        $sent(1); // Nothing new since then.
        $ask();
        $this->travelTo('2027-01-14 10:00:00');
        $this->as($user, $tenant)->patchJson('/api/workspace', ['approval_reminder' => false])->assertSuccessful();
        $sent(1);
        $tenant->fresh()->update(['approval_reminder' => true]);
        $sent(2);
    }
}
