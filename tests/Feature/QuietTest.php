<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Platform\Quiet;
use App\Support\Audit;
use App\Workflows\WorkflowEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuietTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_who_stopped_using_the_app_are_shown(): void
    {
        [$user, $quiet] = $this->workspace('Quiet shop');
        [, $busy] = $this->workspace('Busy shop');
        [, $agency] = $this->workspace('Agency');
        [, $client] = $this->workspace('Client');
        $client->forceFill(['parent_id' => $agency->id])->save();
        Tenant::query()->update(['created_at' => now()->subDays(40)]);
        \DB::table('audit_logs')->delete();
        $did = fn ($tenant, int $days, ?int $actor) => \DB::table('audit_logs')->insert(['tenant_id' => $tenant->id, 'actor_id' => $actor, 'action' => 'x', 'created_at' => now()->subDays($days), 'updated_at' => now()]);
        $did($quiet, 20, $user->id);
        $did($quiet, 1, null); // The agent worked by itself.
        $did($busy, 2, $user->id);
        $did($client, 3, $user->id);

        $names = fn (int $days) => Quiet::find($days)->pluck('name')->all();
        $this->assertSame(['Quiet shop'], $names(7));
        $this->assertSame([], $names(30));

        $this->actingAs(Admin::firstOrCreate(['email' => 'a@example.com'], ['name' => 'A', 'password' => 'secret-secret']), 'admin');
        $this->getJson('/api/admin/workspaces?quiet=14')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Quiet shop');
        $rows = collect($this->getJson('/api/admin/workspaces')->assertOk()->json('data'))->pluck('last_used', 'name');
        $this->assertNotNull($rows['Agency']); // Work for its client counts.
        $this->getJson('/api/admin/overview')->assertOk()->assertJsonCount(1, 'quiet')->assertJsonPath('quiet.0.name', 'Quiet shop');
        $this->getJson("/api/admin/workspaces/{$quiet->id}")->assertOk()->assertJsonPath('steps.store', false)->assertJsonPath('last_used', fn ($v) => str_starts_with($v, now()->subDays(20)->toDateString()));

        $this->inTenant($quiet, fn () => $this->actingAs($user) && Audit::log('back.again'));
        $this->assertSame([], $names(7));
    }

    public function test_an_automation_stops_at_its_daily_limit_and_ignores_repeated_events(): void
    {
        [, $tenant] = $this->workspace('Shop');
        $this->inTenant($tenant, function () {
            $w = Workflow::create(['name' => 'W', 'trigger' => 'order.created', 'steps' => [], 'status' => 'active', 'daily_limit' => 2]);
            $start = fn (string $key) => app(WorkflowEngine::class)->start($w, [], $key);
            $this->assertNotNull($start('a'));
            $this->assertNull($start('a'));
            $this->assertNotNull($start('b'));
            $this->assertNull($start('c'));
            $this->assertSame(2, WorkflowRun::count());
        });
    }
}
