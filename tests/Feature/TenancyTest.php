<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\Campaign;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Experiment;
use App\Models\Icp;
use App\Models\Invitation;
use App\Models\Keyword;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ResearchProject;
use App\Models\Store;
use App\Models\Task;
use App\Models\TextRating;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenancyTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_workspace_and_signs_in(): void
    {
        $this->withHeader('Referer', config('app.url'))->postJson('/api/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-1234', 'workspace' => 'Shop'])
            ->assertOk()->assertJsonPath('tenants.0.role', 'owner')->assertJsonPath('user.verified', false);
        $this->assertAuthenticated();
    }

    public function test_queries_without_tenant_context_fail_closed(): void
    {
        app(TenantContext::class)->set(null);
        $this->expectException(\RuntimeException::class);
        Product::count();
    }

    public function test_every_record_route_hides_other_tenants_data(): void
    {
        [$user, $mine] = $this->workspace('Mine');
        [, $theirs] = $this->workspace('Theirs');
        $ids = $this->inTenant($theirs, function () {
            $store = Store::create(['platform' => 'woocommerce', 'name' => 'S', 'domain' => 'https://s.example']);
            $workflow = Workflow::create(['name' => 'W', 'trigger' => 'manual', 'steps' => [['type' => 'delay', 'minutes' => 1]]]);

            return [
                'agent' => AgentRun::create(['kind' => 'goal', 'title' => 'A', 'steps' => []])->id, 'store' => $store->id, 'account' => ChannelAccount::create(['provider' => 'meta', 'external_id' => '1', 'name' => 'M'])->id, 'product' => Product::create(['store_id' => $store->id, 'external_id' => '1', 'title' => 'Secret'])->id,
                'project' => ResearchProject::create(['title' => 'R', 'category' => 'c', 'country' => 'IN'])->id, 'icp' => Icp::create(['name' => 'I', 'product_category' => 'c'])->id,
                'lead' => Lead::create(['company' => 'L', 'dedupe_key' => 'l'])->id, 'campaign' => Campaign::create(['name' => 'C', 'channel' => 'x', 'objective' => 'o'])->id,
                'item' => ContentItem::create(['type' => 'email', 'title' => 'T'])->id, 'task' => Task::create(['title' => 'T'])->id, 'workflow' => $workflow->id,
                'run' => WorkflowRun::create(['workflow_id' => $workflow->id, 'event_key' => 'k', 'steps' => []])->id, 'approval' => Approval::create(['action_type' => 'approve_content', 'title' => 'A', 'payload' => []])->id,
                'invitation' => Invitation::create(['email' => 'x@example.com', 'role' => 'admin', 'token_hash' => 'h', 'expires_at' => now()->addDay()])->id,
                'contact' => Contact::create(['email' => 'c@example.com'])->id, 'keyword' => Keyword::create(['word' => 'k'])->id, 'experiment' => Experiment::create(['idea' => 'E'])->id,
            ];
        });
        $item = $this->inTenant($theirs, fn () => ContentItem::find($ids['item']));
        $ids += ['rating' => $this->inTenant($theirs, fn () => TextRating::create(['content_item_id' => $item->id, 'user_id' => $theirs->users()->first()->id, 'type' => 'email', 'good' => false])->id), 'user' => $theirs->users()->first()->id, 'client' => $theirs->id, 'tenant' => $theirs->id, 'kind' => 'payment'];

        // These name no record of a workspace: catalogue keys, months, news for everyone, and links with their own secret.
        $free = ['provider', 'key', 'month', 'id', 'token'];
        $checked = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || str_starts_with($route->uri(), 'api/admin') || ! preg_match('/\{(\w+)\}/', $route->uri(), $m) || in_array($m[1], $free, true)) {
                continue;
            }
            $this->assertArrayHasKey($m[1], $ids, "Add a record for {$route->uri()} so this test covers it.");
            $method = $route->methods()[0];
            $id = $m[1] === 'run' && str_contains($route->uri(), 'agent/') ? $ids['agent'] : $ids[$m[1]];
            $uri = '/'.str_replace(["{{$m[1]}}", '{action}', '{step}', '{comment}', '{version}', '{id}'], [(string) $id, 'pause', '0', '1', '1', '1'], $route->uri());
            $this->assertSame(404, $this->as($user, $mine)->json($method, $uri, ['role' => 'admin'])->status(), "{$method} {$uri}");
            $checked++;
        }
        $this->assertGreaterThan(55, $checked);

        foreach (['products' => 'page.data', 'leads' => 'data', 'content' => null, 'approvals' => 'page.data', 'tasks' => 'data', 'research' => 'projects', 'campaigns' => null] as $list => $key) {
            $this->as($user, $mine)->getJson("/api/{$list}")->assertOk()->assertJsonCount(0, $key);
        }
        $this->as($user, $theirs)->getJson('/api/products')->assertForbidden();
    }

    public function test_foreign_ids_in_request_bodies_are_rejected(): void
    {
        [$user, $mine] = $this->workspace();
        [, $theirs] = $this->workspace();
        $icp = $this->inTenant($theirs, fn () => Icp::create(['name' => 'I', 'product_category' => 'c']));
        $this->as($user, $mine)->postJson('/api/leads', ['company' => 'X', 'source_url' => 'https://x.example', 'icp_id' => $icp->id])->assertNotFound();
    }

    public function test_roles_limit_writes(): void
    {
        [$reader, $tenant] = $this->workspace(role: 'readonly');
        $this->as($reader, $tenant)->getJson('/api/home')->assertOk();
        foreach ([['post', 'tasks'], ['post', 'content'], ['post', 'connect/csv'], ['post', 'workspace/invitations'], ['delete', 'workspace'], ['post', 'connect/meta/start'], ['get', 'products/export'], ['get', 'workspace/activity'], ['post', 'agent/setup'], ['put', 'agent/rules']] as [$method, $path]) {
            $this->as($reader, $tenant)->json($method, "/api/{$path}")->assertForbidden();
        }
        [$marketer, $other] = $this->workspace(role: 'marketer');
        $approval = $this->inTenant($other, fn () => Approval::create(['action_type' => 'approve_content', 'title' => 'A', 'payload' => []]));
        $this->as($marketer, $other)->postJson("/api/approvals/{$approval->id}", ['approve' => true])->assertForbidden();
    }

    public function test_invitation_is_bound_to_the_address_and_works_once(): void
    {
        [$owner, $tenant] = $this->workspace();
        $url = $this->as($owner, $tenant)->postJson('/api/workspace/invitations', ['email' => 'new@example.com', 'role' => 'analyst'])->assertCreated()->json('url');
        $token = basename($url);
        $this->as(User::factory()->create(), $tenant)->postJson("/api/invitations/{$token}/accept")->assertUnprocessable();
        $invited = User::factory()->create(['email' => 'new@example.com']);
        $this->as($invited, $tenant)->postJson("/api/invitations/{$token}/accept")->assertOk()->assertJsonPath('tenants.0.role', 'analyst');
        $this->as($invited, $tenant)->postJson("/api/invitations/{$token}/accept")->assertUnprocessable();
    }

    public function test_last_owner_is_protected_and_admin_cannot_promote_to_owner(): void
    {
        [$owner, $tenant] = $this->workspace();
        $admin = User::factory()->create();
        $tenant->users()->attach($admin->id, ['role' => 'admin']);
        $this->as($owner, $tenant)->patchJson("/api/workspace/members/{$owner->id}", ['role' => 'admin'])->assertUnprocessable();
        $this->as($admin, $tenant)->patchJson("/api/workspace/members/{$admin->id}", ['role' => 'owner'])->assertForbidden();
    }
}
