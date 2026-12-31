<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Catalog\Catalog;
use App\Catalog\Keywords;
use App\Models\Keyword;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KeywordTest extends TestCase
{
    use RefreshDatabase;

    private function product(Store $store, string $title, array $more = []): Product
    {
        return Product::create($more + ['store_id' => $store->id, 'external_id' => uniqid(), 'title' => $title, 'status' => 'active']);
    }

    public function test_words_from_research_are_compared_with_the_products(): void
    {
        [$user, $tenant] = $this->workspace();
        $runner = $this->inTenant($tenant, function () {
            $store = Store::create(['platform' => 'csv', 'name' => 'File', 'status' => 'connected']);
            $this->product($store, 'Wool rug', ['description' => 'Made of COTTON too, 100% soft']);
            $this->product($store, 'Old cotton runner', ['status' => 'draft']);
            $project = ResearchProject::create(['title' => 'Q', 'question' => 'Q', 'category' => 'C', 'country' => 'India', 'status' => 'complete', 'findings' => ['keywords' => [['theme' => 'Buying', 'intent' => 'Buy', 'words' => ['Cotton  Runner', 'a wool rug', '100%', '  ', 'linen_x']]]]]);
            Keywords::collect($project);
            Keywords::collect($project);

            return $this->product($store, 'Cotton table runner');
        });
        $page = $this->as($user, $tenant)->getJson('/api/keywords')->assertOk()->assertJsonPath('products', 2)->assertJsonCount(4, 'page.data');
        $used = array_column($page->json('page.data'), 'products', 'word');
        ksort($used);
        $this->assertSame(['100%' => 1, 'a wool rug' => 1, 'cotton runner' => 1, 'linen_x' => 0], $used);

        $this->as($user, $tenant)->postJson('/api/keywords', ['words' => ['Cotton runner', 'runner gift']])->assertCreated()->assertJsonPath('added', 1);
        $this->as($user, $tenant)->getJson("/api/products/{$runner->id}")->assertJsonPath('missing_words', ['runner gift']);

        // A hidden word stays out, even when research finds it again.
        $this->inTenant($tenant, fn () => $this->assertSame(['cotton runner', 'runner gift'], array_slice(Keywords::for($runner), 0, 2)));
        $id = $this->inTenant($tenant, fn () => Keyword::where('word', 'cotton runner')->value('id'));
        $this->as($user, $tenant)->patchJson("/api/keywords/{$id}", ['hidden' => true])->assertOk();
        $this->inTenant($tenant, function () use ($runner) {
            Keywords::collect(ResearchProject::first());
            $this->assertNotContains('cotton runner', Keywords::for($runner));
            $this->assertStringContainsString('runner gift', app(Prompts::class)->listing($runner, Keywords::for($runner))->prompt);
        });
        $this->as($user, $tenant)->getJson('/api/keywords?show=hidden')->assertJsonCount(1, 'page.data')->assertJsonPath('hidden', 1);

        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->patchJson("/api/keywords/{$id}", ['hidden' => false])->assertNotFound();
        $this->as($other, $theirs)->postJson('/api/keywords', ['words' => ['cotton runner']])->assertJsonPath('added', 1);
        [$analyst, $third] = $this->workspace('Third', 'analyst');
        $this->as($analyst, $third)->postJson('/api/keywords', ['words' => ['x']])->assertForbidden();
    }

    public function test_what_people_entered_moves_to_the_product_of_the_real_shop(): void
    {
        [, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $web = Store::create(['platform' => 'web', 'name' => 'Site', 'domain' => 'https://shop.example']);
            $shop = Store::create(['platform' => 'shopify', 'name' => 'Shop', 'domain' => 'shop.example', 'status' => 'connected']);
            $this->product($web, 'Blanket', ['facts' => ['Washable'], 'not_true' => ['Organic'], 'unit_cost' => 40]);
            $real = $this->product($shop, 'Blanket', ['facts' => ['Woven in Jaipur']]);
            app(Catalog::class)->adopt($shop);
            $this->assertSame([['Woven in Jaipur'], ['Organic'], '40.00'], array_values($real->fresh()->only(['facts', 'not_true', 'unit_cost'])));
            $this->assertFalse(Store::whereKey($web->id)->exists());
        });
    }
}
