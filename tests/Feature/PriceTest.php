<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Models\Admin;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\Product;
use App\Models\Store;
use App\Models\TextRating;
use App\Studio\Ratings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceTest extends TestCase
{
    use RefreshDatabase;

    private const RULES = ['currency' => 'INR', 'tax' => 25, 'fee_percent' => 10, 'fee_fixed' => 5, 'shipping' => 15, 'margin' => 30];

    private function product(string $title, ?float $price = 200, string $currency = 'INR'): Product
    {
        $store = Store::firstOrCreate(['platform' => 'csv'], ['name' => 'File', 'status' => 'connected']);

        return Product::create(['store_id' => $store->id, 'external_id' => $title, 'title' => $title, 'price' => $price, 'currency' => $currency, 'status' => 'active']);
    }

    public function test_a_price_is_checked_against_cost_fees_and_tax(): void
    {
        [$user, $tenant] = $this->workspace();
        [$good, $weak, $loss, $euro, $free] = $this->inTenant($tenant, fn () => [$this->product('Good'), $this->product('Weak'), $this->product('Loss'), $this->product('Euro', 200, 'EUR'), $this->product('Free', 0)]);
        $this->as($user, $tenant)->getJson('/api/prices')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('count.missing', 5);
        $this->as($user, $tenant)->putJson('/api/prices/rules', ['tax' => -1] + self::RULES)->assertStatus(422);
        $this->as($user, $tenant)->putJson('/api/prices/rules', self::RULES)->assertNoContent();
        $this->as($user, $tenant)->putJson('/api/prices/costs', ['costs' => [['id' => $good->id, 'cost' => 60], ['id' => $weak->id, 'cost' => 100], ['id' => $loss->id, 'cost' => 130.5], ['id' => $euro->id, 'cost' => 1], ['id' => $free->id, 'cost' => 1]]])->assertNoContent();

        // 200 with 25% tax inside is 160 without. Minus 20 fee, 5, 15 and 60 leaves 60, which is 37.5% of 160.
        $check = $this->as($user, $tenant)->getJson("/api/products/{$good->id}")->assertOk()->json('prices.check');
        $this->assertEquals([60, 37.5], [$check['left'], $check['margin']]);
        // 80 / (1 / 1.25 - 0.1) and 80 / (0.7 / 1.25 - 0.1), rounded up.
        $this->assertEquals([114.29, 173.92], [$check['lowest'], $check['wanted']]);
        // At 160: 128 - 16 - 20 - 60 = 32, so 87.5% more pieces.
        $this->assertEquals(['percent' => 20, 'price' => 160, 'left' => 32, 'more' => 88], $check['discounts'][1]);

        $page = $this->as($user, $tenant)->getJson('/api/prices')->assertOk()->assertJsonPath('ready', true)->assertJsonPath('count', ['n' => 5, 'loss' => 1, 'low' => 2, 'missing' => 2]);
        $this->assertSame(['Loss', 'Weak', 'Good', 'Euro', 'Free'], array_column($page->json('page.data'), 'title'));
        $this->assertNull($page->json('page.data.0.check.discounts.0.more'));
        $this->assertNull($page->json('page.data.3.check'));
        $this->assertSame(['Loss', 'Weak'], array_column($this->as($user, $tenant)->getJson('/api/prices?show=low')->json('page.data'), 'title'));
        $this->assertSame(['Weak'], array_column($this->as($user, $tenant)->getJson('/api/prices?search=wea')->json('page.data'), 'title'));

        // Fees and tax that eat every price give no price at all.
        $this->as($user, $tenant)->putJson('/api/prices/rules', ['fee_percent' => 80] + self::RULES)->assertNoContent();
        $this->assertNull($this->as($user, $tenant)->getJson("/api/products/{$good->id}")->json('prices.check.lowest'));

        // An empty cost is unknown again, and the AI never sees what a product costs.
        $this->inTenant($tenant, fn () => $this->assertStringNotContainsString('130.5', app(Prompts::class)->listing($loss->fresh())->prompt));
        $this->as($user, $tenant)->putJson('/api/prices/costs', ['costs' => [['id' => $good->id, 'cost' => null]]])->assertNoContent();
        $this->assertNull($this->as($user, $tenant)->getJson("/api/products/{$good->id}")->json('prices.check'));
    }

    public function test_costs_belong_to_one_workspace(): void
    {
        [$user, $tenant] = $this->workspace();
        [$other, $theirs] = $this->workspace('Other');
        [$viewer, $third] = $this->workspace('Third', 'analyst');
        $p = $this->inTenant($tenant, fn () => $this->product('Mine'));
        $this->as($other, $theirs)->putJson('/api/prices/costs', ['costs' => [['id' => $p->id, 'cost' => 5]]])->assertNoContent();
        $this->inTenant($tenant, fn () => $this->assertNull($p->fresh()->unit_cost));
        $this->as($other, $theirs)->getJson('/api/prices')->assertJsonCount(0, 'page.data');
        $this->as($viewer, $third)->putJson('/api/prices/rules', self::RULES)->assertForbidden();
    }

    public function test_the_next_text_avoids_what_people_did_not_like(): void
    {
        [$user, $tenant] = $this->workspace();
        [$p, $a, $b, $own] = $this->inTenant($tenant, fn () => [$p = $this->product('Rug'),
            ContentItem::create(['type' => 'listing', 'product_id' => $p->id, 'title' => 'A', 'body' => 'x', 'status' => 'review', 'prompt_version' => 'v']),
            ContentItem::create(['type' => 'social_caption', 'title' => 'B', 'body' => 'x', 'status' => 'draft', 'prompt_version' => 'v']),
            ContentItem::create(['type' => 'social_caption', 'title' => 'Own', 'body' => 'x', 'status' => 'draft'])]);
        $approval = $this->inTenant($tenant, fn () => Approval::create(['action_type' => 'publish_product', 'title' => 'A', 'payload' => ['product_id' => $p->id], 'content_item_id' => $a->id, 'status' => 'pending']));
        $url = "/api/content/{$b->id}/rating";
        $this->as($user, $tenant)->postJson("/api/content/{$own->id}/rating", ['good' => false])->assertStatus(422);
        $this->as($user, $tenant)->postJson($url, ['good' => false, 'reasons' => ['wrong']])->assertStatus(422);
        $this->as($user, $tenant)->postJson($url, ['good' => false, 'reasons' => ['long'], 'note' => 'Do not start with a question'])->assertOk()->assertJsonPath('rating.good', false);
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => false, 'note' => 'Say cotton, not fabric'])->assertOk();
        $prompt = fn () => $this->inTenant($tenant, fn () => app(Prompts::class)->listing($p)->prompt);
        $this->assertStringContainsString('It was too long. Do not start with a question', $prompt());
        $this->assertStringContainsString('Say cotton, not fabric', $prompt());

        // One remark can be taken out. Somebody who changes their mind has one rating, not two.
        preg_match('/const REASONS[^{]*\{(.*?)\}/', file_get_contents(resource_path('js/tenant/types.ts')), $m);
        foreach (Ratings::REASONS as $key => $text) {
            $this->assertStringContainsString("{$key}: '{$text}'", $m[1]);
        }
        $id = $this->as($user, $tenant)->getJson('/api/brand')->assertJsonCount(2, 'remarks')->json('remarks.0.id');
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->deleteJson("/api/brand/remarks/{$id}")->assertNotFound();
        $this->as($user, $tenant)->deleteJson("/api/brand/remarks/{$id}")->assertOk()->assertJsonCount(1, 'remarks');
        $this->assertStringNotContainsString('Say cotton', $prompt());
        $this->as($user, $tenant)->postJson($url, ['good' => true])->assertOk()->assertJsonPath('rating.good', true);
        $this->assertStringNotContainsString('It was too long', $prompt());
        $this->inTenant($tenant, fn () => $this->assertSame(2, TextRating::count()));

        // A rewrite is a new text to judge.
        $this->travel(1)->minutes();
        $this->inTenant($tenant, fn () => ContentVersion::create(['content_item_id' => $b->id, 'title' => 'B', 'body' => 'x', 'reason' => 'rewrite']));
        $this->as($user, $tenant)->getJson("/api/content/{$b->id}")->assertJsonPath('rating', null);
    }

    public function test_super_admins_see_counts_but_no_texts(): void
    {
        foreach (['One', 'Two'] as $name) {
            [$user, $tenant] = $this->workspace($name);
            $this->inTenant($tenant, function () use ($user) {
                $make = fn (string $status, ?string $version = 'v') => ContentItem::create(['type' => 'pin', 'title' => 'Secret title', 'body' => 'x', 'status' => $status, 'prompt_version' => $version]);
                $edited = $make('published');
                ContentVersion::create(['content_item_id' => $edited->id, 'title' => 'Old', 'body' => 'x', 'reason' => 'edit']);
                $rejected = $make('rejected');
                $make('approved');
                $make('draft');
                $make('published', null);
                TextRating::create(['content_item_id' => $rejected->id, 'user_id' => $user->id, 'type' => 'pin', 'good' => false, 'reasons' => ['tone'], 'note' => 'Secret note']);
                TextRating::create(['content_item_id' => $edited->id, 'user_id' => $user->id, 'type' => 'pin', 'good' => true]);
            });
        }
        $this->getJson('/api/admin/text-quality')->assertUnauthorized();
        $data = $this->actingAs(Admin::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-123']), 'admin')->getJson('/api/admin/text-quality')->assertOk();
        $figures = ['written' => 8, 'used' => 4, 'unchanged' => 2, 'rejected' => 2, 'good' => 2, 'bad' => 2];
        $data->assertJsonPath('total', $figures)->assertJsonPath('types', [['type' => 'pin'] + $figures])->assertJsonPath('reasons.0', ['reason' => 'tone', 'n' => 2]);
        $this->assertStringNotContainsString('Secret', $data->getContent());
    }
}
