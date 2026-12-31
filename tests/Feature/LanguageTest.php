<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Ai\Writer;
use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\ServiceProvider;
use App\Models\Store;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AccountDeleted;
use App\Platform\Devices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Texts in other languages, signed-in devices and leaving. */
class LanguageTest extends TestCase
{
    use RefreshDatabase;

    private function ai(array $answer): void
    {
        ServiceProvider::create(['kind' => 'ai', 'driver' => 'custom', 'name' => 'one', 'position' => 1, 'config' => ['key' => 'k', 'url' => 'https://one.example/v1', 'model' => 'm']]);
        Http::fake(['one.example/*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode($answer)], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
    }

    private function german(array $more = []): array
    {
        return $more + ['title' => 'Decke aus Baumwolle', 'body' => 'Für 1.299 Rupien, 150 cm lang.', 'meta_title' => 'Decke', 'meta_description' => '', 'hashtags' => [], 'faqs' => []];
    }

    public function test_an_approved_listing_is_translated_without_touching_the_shop(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->ai($this->german());
        $item = $this->inTenant($tenant, function () {
            $store = Store::create(['name' => 'S', 'platform' => 'shopify', 'domain' => 'd.example', 'status' => 'connected']);
            $product = Product::create(['store_id' => $store->id, 'external_id' => '1', 'title' => 'Cotton blanket', 'status' => 'active']);

            return ContentItem::create(['type' => 'listing', 'product_id' => $product->id, 'title' => 'Cotton blanket', 'body' => 'For 1,299 rupees, 150 cm long.', 'status' => 'draft', 'meta' => ['meta_title' => 'Blanket', 'image_url' => 'https://a.example/media/x/1.jpg']]);
        });
        $path = "/api/content/{$item->id}/translate";
        $this->as($user, $tenant)->postJson($path, ['language' => 'German'])->assertUnprocessable();
        DB::table('content_items')->where('id', $item->id)->update(['status' => 'published']);
        $this->postJson($path, ['language' => 'Klingon'])->assertJsonValidationErrors('language');
        $id = $this->postJson($path, ['language' => 'German'])->assertCreated()->json('id');
        $this->postJson($path, ['language' => 'German'])->assertUnprocessable();

        $new = $this->getJson("/api/content/{$id}")->assertOk()->assertJsonPath('type', 'translated_listing')->assertJsonPath('status', 'draft')->assertJsonPath('meta.language', 'German')->assertJsonPath('meta.meta_title', 'Decke')->assertJsonPath('warnings', []);
        $this->assertArrayNotHasKey('image_url', $new->json('meta'));
        $this->getJson("/api/content/{$item->id}")->assertJsonPath('translations.0.language', 'German')->assertJsonPath('title', 'Cotton blanket');
        $this->postJson("/api/content/{$id}/send")->assertOk();
        // Approving it must never replace the text in the shop.
        $this->assertSame('approve_content', $this->inTenant($tenant, fn () => Approval::sole()->action_type));
        $this->postJson("/api/content/{$id}/rewrite")->assertUnprocessable();
    }

    public function test_a_changed_number_is_reported(): void
    {
        $this->assertSame([], Writer::numbers('1,299 rupees, 150 cm, 2.5 kg', '१,२९९ रुपये, 150 cm, 2,5 kg'));
        $this->assertSame(['The number 150 is missing in the translation', 'The number 160 is not in the original text'], Writer::numbers('150 cm', '160 cm'));
        $this->assertSame([], Writer::numbers('Set of 6', 'مجموعة من ٦'));
    }

    public function test_without_ai_nothing_is_translated_or_paid(): void
    {
        [$user, $tenant] = $this->workspace();
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'email', 'title' => 'News', 'body' => 'Hello', 'status' => 'approved']));
        $this->as($user, $tenant)->postJson("/api/content/{$item->id}/translate", ['language' => 'French'])->assertUnprocessable();
        $this->inTenant($tenant, function () {
            $this->assertSame(1, ContentItem::count());
            $this->assertSame(0, AiUsage::where('status', 'succeeded')->count());
        });
        // A template writes in the language of the brief, so nothing else is claimed.
        $id = $this->postJson('/api/content', ['type' => 'email', 'brief' => 'Our new blanket', 'language' => 'French'])->assertCreated()->json('id');
        $this->assertArrayNotHasKey('language', $this->getJson("/api/content/{$id}")->json('meta'));
    }

    public function test_new_texts_use_the_chosen_or_the_usual_language(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->ai(['title' => 'T', 'body' => 'B', 'hashtags' => [], 'image_idea' => '', 'to_confirm' => []]);
        $asked = fn (string $words) => Http::assertSent(fn ($r) => str_contains($r->body(), $words));
        $this->as($user, $tenant)->patchJson('/api/workspace', ['profile' => ['language' => 'Hindi']])->assertOk()->assertJsonPath('profile.language', 'Hindi');
        $this->postJson('/api/content', ['type' => 'email', 'brief' => 'News'])->assertCreated();
        $asked('Write in Hindi.');
        $id = $this->postJson('/api/content', ['type' => 'email', 'brief' => 'News', 'language' => 'French'])->assertCreated()->json('id');
        $asked('Write in French.');
        $this->postJson("/api/content/{$id}/rewrite")->assertOk()->assertJsonPath('meta.language', 'French');
    }

    public function test_both_language_lists_are_the_same(): void
    {
        preg_match('/LANGUAGES = \[(.*?)\]/', file_get_contents(resource_path('js/tenant/types.ts')), $m);
        $this->assertSame(Prompts::LANGUAGES, array_map(fn ($l) => trim($l, " '"), explode(',', $m[1])));
    }

    private function signedIn(string $id, int $user, string $guard, int $ago = 0): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140 Safari/537', 'payload' => base64_encode(json_encode([Auth::guard($guard)->getName() => $user])), 'last_activity' => now()->subMinutes($ago)->getTimestamp()]);
    }

    public function test_people_see_and_end_only_their_own_sign_ins(): void
    {
        [$user, $tenant] = $this->workspace();
        $this->signedIn('phone', $user->id, 'web');
        $this->signedIn('old', $user->id, 'web', 100000);
        $this->signedIn('boss', $user->id, 'admin'); // A super admin with the same number.
        $this->signedIn('other', $user->id + 1, 'web');
        $token = $user->remember_token;
        $this->as($user, $tenant)->getJson('/api/devices')->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Chrome on Windows')->assertJsonPath('0.this', false);
        $this->postJson('/api/devices/sign-out-others')->assertOk()->assertJsonPath('ended', 1);
        $this->assertSame(['boss', 'old', 'other'], DB::table('sessions')->orderBy('id')->pluck('id')->all());
        $this->assertNotSame($token, $user->fresh()->remember_token);
        $this->assertSame('Safari on iPhone', Devices::name('Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) Version/19 Safari/604'));
        $this->assertSame('Unknown browser on an unknown device', Devices::name(''));
    }

    public function test_the_only_owner_cannot_leave(): void
    {
        [$owner, $tenant] = $this->workspace('Shop');
        $this->as($owner, $tenant)->postJson("/api/leave/{$tenant->id}")->assertUnprocessable();
        $this->deleteJson('/api/account', ['password' => 'wrong'])->assertJsonValidationErrors('password');
        $this->deleteJson('/api/account', ['password' => 'password'])->assertUnprocessable()->assertSee('Shop');
        $this->assertNotNull($owner->fresh());

        $second = User::factory()->create();
        $tenant->users()->attach($second->id, ['role' => 'owner']);
        $this->as($owner, $tenant)->postJson("/api/leave/{$tenant->id}")->assertNoContent();
        $this->assertSame([$second->id], $tenant->users()->pluck('users.id')->all());
        $this->postJson("/api/leave/{$tenant->id}")->assertNotFound();
    }

    public function test_a_deleted_account_is_gone_but_its_work_stays(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace('Shop', 'marketer');
        [$task, $text] = $this->inTenant($tenant, fn () => [Task::create(['title' => 'Call', 'user_id' => $user->id])->id, ContentItem::create(['type' => 'email', 'title' => 'News', 'status' => 'draft', 'created_by' => $user->id])->id]);
        $this->signedIn('phone', $user->id, 'web');
        $this->signedIn('boss', $user->id, 'admin');
        $this->as($user, $tenant)->putJson("/api/content/{$text}", ['title' => 'News 2'])->assertOk();
        $user->forceFill(['remember_token' => 'abc'])->save();
        $this->as($user->fresh(), $tenant)->deleteJson('/api/account', ['password' => 'password'])->assertNoContent();

        $this->assertNull(User::find($user->id));
        $this->assertGuest('web');
        $this->assertSame(['boss'], DB::table('sessions')->pluck('id')->all());
        $this->assertDatabaseHas('tasks', ['id' => $task, 'user_id' => null]);
        $this->assertDatabaseHas('content_items', ['id' => $text, 'title' => 'News 2', 'created_by' => null]);
        $this->assertDatabaseMissing('audit_logs', ['target' => $user->email]);
        Notification::assertSentOnDemand(AccountDeleted::class);
    }
}
