<?php

namespace Tests\Feature;

use App\Catalog\OwnList;
use App\Models\AgentRun;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class OwnListTest extends TestCase
{
    use RefreshDatabase;

    public function test_typed_lines_are_understood(): void
    {
        $read = fn (string $line) => array_values(array_diff_key(array_values(OwnList::parse($line))[0] ?? [], ['external_id' => 1]));
        foreach ([
            'Blue runner' => ['Blue runner'], 'Blue runner, 899' => ['Blue runner', '899'], 'Blue runner, ₹1,299' => ['Blue runner', '1299'], 'Sofa; Rs. 1,25,000.50' => ['Sofa', '125000.50'],
            'Runner, 899, hand printed, 40 x 180 cm' => ['Runner', '899', 'hand printed, 40 x 180 cm'], 'Napkins, 4 pieces, 450' => ['Napkins, 4 pieces', '450'], 'Runner, 899, 40 pieces' => ['Runner', '899', '40 pieces'],
            'Mug, blue, large' => ['Mug, blue, large'], 'નેપકિન, 450' => ['નેપકિન', '450'],
        ] as $line => $expected) {
            $this->assertSame($expected, $read($line), $line);
        }
        $this->assertSame([], OwnList::parse(" \n , \n"));
        $this->assertCount(2, OwnList::parse("Mug, 100\nMug, 120\nCup"));
    }

    public function test_products_are_typed_in_and_updated_by_name(): void
    {
        [$user, $tenant] = $this->workspace('Shop');
        $post = fn (string $list) => $this->as($user, $tenant)->postJson('/api/connect/typed', ['list' => $list]);
        $post("Runner, 899, hand printed\nનેપકિન, 450\nટુવાલ, 300")->assertOk()->assertJsonPath('saved', 3);
        $post('Runner, 950')->assertOk();
        $this->inTenant($tenant, function () {
            $this->assertSame(3, Product::count());
            $p = Product::where('title', 'Runner')->first();
            $this->assertSame([950.0, 'hand printed'], [(float) $p->price, $p->description]);
        });
        $post('')->assertStatus(422);
        $post(implode("\n", range(1, 201)))->assertStatus(422);

        // The same names in a file are products of their own too.
        $file = UploadedFile::fake()->createWithContent('p.csv', "title,price\nનેપકિન,450\nટુવાલ,300\n");
        $this->as($user, $tenant)->post('/api/connect/csv', ['file' => $file, 'name' => 'File'])->assertOk()->assertJsonPath('saved', 2);
    }

    public function test_a_business_without_products_still_gets_posts_and_a_campaign(): void
    {
        [$user, $tenant] = $this->workspace('Asha Home');
        $id = $this->as($user, $tenant)->postJson('/api/agent/setup', ['about' => 'Hand printed cotton table linen from Jaipur'])->assertCreated()->json('id');
        $run = $this->inTenant($tenant, function () use ($id) {
            $this->assertSame(4, ContentItem::where('agent_run_id', $id)->count());
            $this->assertStringContainsString('table linen', ContentItem::where('type', 'social_caption')->first()->body);
            $this->assertSame(1, Campaign::count());

            return AgentRun::find($id);
        });
        $this->assertSame('done', $run->status);
        $this->as($user, $tenant)->getJson("/api/agent/runs/{$id}")->assertOk()->assertJsonPath('products', 0)->assertJsonPath('pending', 4);
    }

    public function test_files_from_excel_in_other_regions_are_read(): void
    {
        [$user, $tenant] = $this->workspace();
        $files = [
            "title;price;description\nTischläufer;1.299,50;Grün, 180 cm\n" => 'Windows-1252',
            "title\tprice\nનેપકિન\t450\n" => 'UTF-16LE',
            "title,price\nBlanket,\"1,299.50\"\n" => 'UTF-8',
        ];
        foreach ($files as $text => $as) {
            $file = UploadedFile::fake()->createWithContent('list.csv', ($as === 'UTF-16LE' ? "\xFF\xFE" : '').mb_convert_encoding($text, $as, 'UTF-8'));
            $this->as($user, $tenant)->post('/api/connect/csv', ['file' => $file, 'name' => 'List', 'currency' => 'INR'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('saved', 1)->assertJsonPath('problems', []);
        }
        $this->inTenant($tenant, fn () => $this->assertEquals(['Tischläufer' => '1299.50', 'નેપકિન' => '450.00', 'Blanket' => '1299.50'], Product::pluck('price', 'title')->all()));
        $export = $this->as($user, $tenant)->get('/api/products/export')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFsku,title", $export);
        $again = UploadedFile::fake()->createWithContent('products.csv', $export);
        $this->as($user, $tenant)->post('/api/connect/csv', ['file' => $again, 'name' => 'List', 'currency' => 'INR'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('saved', 3);
    }
}
