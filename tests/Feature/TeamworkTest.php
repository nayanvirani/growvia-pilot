<?php

namespace Tests\Feature;

use App\Ai\Prompts;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Catalog\Catalog;
use App\Models\Admin;
use App\Models\ContentItem;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkspaceNote;
use App\Notifications\TaskAssigned;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Facts the AI remembers, tasks for one person, and what super admins note about a customer. */
class TeamworkTest extends TestCase
{
    use RefreshDatabase;

    private function product($tenant): Product
    {
        return $this->inTenant($tenant, function () {
            $store = Store::create(['name' => 'S', 'platform' => 'csv', 'status' => 'connected']);
            app(Catalog::class)->saveProducts($store, [['external_id' => 'p', 'title' => 'Scarf', 'stock' => 3, 'currency' => 'INR']]);

            return Product::sole();
        });
    }

    private function admin(): static
    {
        return $this->actingAs(Admin::firstOrCreate(['email' => 'boss@example.com'], ['name' => 'Boss', 'password' => 'secret-123']), 'admin');
    }

    public function test_answers_become_facts_and_are_not_asked_again(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->product($tenant);
        $item = $this->inTenant($tenant, fn () => ContentItem::create(['type' => 'social_caption', 'channel' => 'Facebook', 'product_id' => $product->id, 'title' => 'T', 'body' => 'B', 'status' => 'draft', 'questions' => [
            ['text' => 'It is made of wool.', 'answer' => null], ['text' => 'It is waterproof', 'answer' => null], ['text' => 'The picture is honest', 'answer' => null, 'kind' => 'picture', 'url' => 'x'], ['text' => 'It is blue', 'answer' => null],
        ]]));
        $save = fn (array $answers) => $this->as($user, $tenant)->putJson("/api/content/{$item->id}", ['title' => 'T', 'body' => 'B', 'answers' => $answers])->assertOk();
        $save([0 => 'yes', 1 => 'no']);
        $facts = fn () => $this->inTenant($tenant, fn () => array_values($product->fresh()->only(['facts', 'not_true'])));
        $this->assertSame([['It is made of wool.'], ['It is waterproof']], $facts());
        $save([1 => 'yes']); // Somebody checked again: the newest answer counts.
        $this->assertSame([['It is made of wool.', 'It is waterproof'], null], $facts());

        $this->inTenant($tenant, function () use ($product) {
            $prompts = app(Prompts::class);
            $this->assertStringContainsString('"confirmed_facts":["It is made of wool.","It is waterproof"]', $prompts->listing($product->fresh())->prompt);
            $this->assertStringContainsString('"confirmed_facts":["It is made of wool."', $prompts->content('email', null, 'x', $product->fresh())->prompt);
            $writer = app(Writer::class);
            $new = (new \ReflectionMethod($writer, 'save'))->invoke($writer, ['type' => 'listing', 'product_id' => $product->id, 'title' => 'T', 'body' => 'B', 'meta' => []], ['it is made of WOOL', 'It is warm']);
            $this->assertSame(['It is warm'], array_column($new->questions, 'text'));
            $this->assertStringContainsString('It is waterproof', $writer->listing($product->fresh())->body); // Also in the simple template.
            // A shop sync keeps them.
            app(Catalog::class)->saveProducts($product->store, [['external_id' => 'p', 'title' => 'New name', 'stock' => 3, 'currency' => 'INR']]);
            $this->assertCount(2, $product->fresh()->facts);
        });
    }

    public function test_confirming_on_approval_and_editing_facts_by_hand(): void
    {
        [$user, $tenant] = $this->workspace();
        $product = $this->product($tenant);
        $approval = $this->inTenant($tenant, function () use ($product) {
            $item = ContentItem::create(['type' => 'listing', 'product_id' => $product->id, 'title' => 'T', 'body' => 'B', 'status' => 'draft', 'questions' => [['text' => 'It is warm', 'answer' => null]]]);

            return app(Approvals::class)->request($item);
        });
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}", ['approve' => true, 'confirmed' => true])->assertOk();
        $this->assertSame(['It is warm'], $this->inTenant($tenant, fn () => $product->fresh()->facts));

        $url = "/api/products/{$product->id}/facts";
        $this->as($user, $tenant)->putJson($url, ['facts' => ['  Woven in   Jaipur ', 'woven in jaipur.', 'Warm'], 'not_true' => ['Organic', 'warm']])->assertOk()->assertExactJson(['facts' => ['woven in jaipur.', 'Warm'], 'not_true' => ['Organic']]);
        $this->as($user, $tenant)->getJson("/api/products/{$product->id}")->assertJsonPath('not_true', ['Organic']);
        $this->as($user, $tenant)->putJson($url, ['facts' => [], 'not_true' => []])->assertOk()->assertExactJson(['facts' => null, 'not_true' => null]);
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->putJson($url, ['facts' => [], 'not_true' => []])->assertNotFound();
        $tenant->users()->attach($other, ['role' => 'analyst']);
        $this->as($other, $tenant)->putJson($url, ['facts' => [], 'not_true' => []])->assertForbidden();
    }

    public function test_a_task_can_be_given_to_a_person_changed_and_deleted(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace();
        $colleague = User::factory()->create(['name' => 'Asha']);
        $tenant->users()->attach($colleague, ['role' => 'marketer']);
        [$stranger] = $this->workspace('Other');
        $id = $this->as($user, $tenant)->postJson('/api/tasks', ['title' => 'Photos', 'user_id' => $colleague->id, 'due_on' => '2027-02-03'])->assertSuccessful()->json('id');
        Notification::assertSentToTimes($colleague, TaskAssigned::class, 1);
        $url = "/api/tasks/{$id}";
        $this->as($user, $tenant)->patchJson($url, ['title' => 'Take photos'])->assertOk()->assertJsonPath('user_id', $colleague->id);
        $this->as($user, $tenant)->patchJson($url, ['user_id' => $stranger->id])->assertJsonValidationErrors('user_id');
        $this->as($user, $tenant)->postJson('/api/tasks', ['title' => 'My own', 'user_id' => $user->id])->assertSuccessful();
        Notification::assertCount(1); // Nobody is told about a small change or about their own task.
        $this->as($user, $tenant)->getJson('/api/tasks')->assertJsonCount(2, 'data')->assertJsonPath('data.0.user.name', 'Asha')->assertJsonMissingPath('data.0.user.email');
        $this->as($colleague, $tenant)->getJson('/api/tasks?mine=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Take photos');
        $this->assertSame([['id' => $colleague->id, 'name' => 'Asha', 'manager' => false]], array_values(array_filter($this->as($user, $tenant)->getJson('/api/people')->assertJsonCount(2)->json(), fn ($p) => $p['name'] === 'Asha')));

        $this->as($user, $tenant)->deleteJson("/api/workspace/members/{$colleague->id}")->assertNoContent();
        $this->assertNull($this->inTenant($tenant, fn () => Task::find($id)->user_id));
        $this->as($stranger, $stranger->tenants()->first())->deleteJson($url)->assertNotFound();
        $analyst = User::factory()->create();
        $tenant->users()->attach($analyst, ['role' => 'analyst']);
        $this->as($analyst, $tenant)->deleteJson($url)->assertForbidden();
        $this->as($user, $tenant)->deleteJson($url)->assertNoContent();
        $this->assertSame(1, $this->inTenant($tenant, fn () => Task::count()));
    }

    public function test_super_admins_keep_private_notes_with_reminders(): void
    {
        [$user, $tenant] = $this->workspace();
        [, $second] = $this->workspace('Second');
        $url = "/api/admin/workspaces/{$tenant->id}/notes";
        $this->admin()->postJson($url, ['text' => 'Pays late, call first', 'remind_on' => now()->toDateString()])->assertOk()->assertJsonPath('notes.0.admin.name', 'Boss');
        $this->admin()->postJson($url, ['text' => ''])->assertUnprocessable();
        $id = WorkspaceNote::sole()->id;
        $this->admin()->getJson('/api/admin/overview')->assertJsonPath('reminders.0.name', 'Acme')->assertJsonPath('reminders.0.text', 'Pays late, call first');
        $this->admin()->putJson("/api/admin/workspaces/{$second->id}/notes/{$id}", ['remind_on' => null])->assertNotFound();
        $this->admin()->putJson("{$url}/{$id}", ['remind_on' => null])->assertOk()->assertJsonPath('notes.0.text', 'Pays late, call first');
        $this->admin()->getJson('/api/admin/overview')->assertJsonCount(0, 'reminders');
        $this->assertStringNotContainsString('Pays late', $this->as($user, $tenant)->get('/api/workspace/export')->assertOk()->streamedContent());
        $this->as($user, $tenant)->getJson('/api/workspace/activity')->assertDontSee('Pays late');
        $this->admin()->deleteJson("{$url}/{$id}")->assertOk()->assertJsonCount(0, 'notes');
    }

    public function test_super_admins_filter_and_export_workspaces(): void
    {
        [$user, $soon] = $this->workspace('Soon');
        [, $later] = $this->workspace('Later');
        [, $client] = $this->workspace('Client');
        $client->update(['parent_id' => $soon->id]);
        $plan = Plan::where('id', '!=', $soon->plan_id)->value('id');
        $later->update(['plan_id' => $plan]);
        foreach ([[$soon, 5], [$client, 5], [$later, 60]] as [$t, $days]) {
            DB::table('subscriptions')->where('tenant_id', $t->id)->update(['period_end' => now()->addDays($days)]);
        }
        $names = fn (string $q) => array_column($this->admin()->getJson("/api/admin/workspaces?{$q}")->assertOk()->json('data'), 'name');
        $this->assertSame(['Soon'], $names('ending=7'));
        $this->assertSame(['Later'], $names("plan={$plan}"));
        $this->assertSame(['Client', 'Later', 'Soon'], $names(''));
        $csv = $this->admin()->get('/api/admin/workspaces/export?ending=7')->assertOk()->streamedContent();
        $this->assertStringContainsString('Soon,', $csv);
        $this->assertStringContainsString($user->email, $csv);
        $this->assertStringNotContainsString('Later', $csv);
        $this->assertSame(3, Subscription::acrossTenants()->count());
    }
}
