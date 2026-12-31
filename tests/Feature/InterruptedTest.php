<?php

namespace Tests\Feature;

use App\Jobs\ExecuteApproval;
use App\Jobs\RunWorkflow;
use App\Jobs\SyncStore;
use App\Models\Admin;
use App\Models\Alert;
use App\Models\Approval;
use App\Models\Payment;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InterruptedTest extends TestCase
{
    use RefreshDatabase;

    public function test_work_that_was_cut_off_is_shown_and_can_be_tried_again(): void
    {
        [$user, $tenant] = $this->workspace('Shop');
        [$approval, $done, $run, $sync] = $this->inTenant($tenant, function () {
            $make = fn (string $status) => Approval::create(['action_type' => 'approve_content', 'title' => "Text {$status}", 'payload' => []])->forceFill(['status' => $status]);
            ($a = $make('executing'))->save();
            ($b = $make('executed'))->save();
            $w = Workflow::create(['name' => 'W', 'trigger' => 'order.created', 'steps' => [], 'status' => 'active', 'daily_limit' => 5]);
            $r = WorkflowRun::create(['workflow_id' => $w->id, 'event_key' => 'k', 'context' => [], 'steps' => [['type' => 'action', 'action' => 'notify']], 'log' => []]);
            $r->update(['status' => 'running']);
            $store = Store::create(['platform' => 'shopify', 'name' => 'S', 'domain' => 's.example', 'currency' => 'INR', 'status' => 'connected']);
            $s = SyncRun::create(['store_id' => $store->id, 'resource' => 'products', 'initial' => true]);

            return [$a, $b, $r, $s];
        });
        foreach ([[ExecuteApproval::class, $approval], [ExecuteApproval::class, $done], [RunWorkflow::class, $run], [SyncStore::class, $sync]] as [$job, $record]) {
            (new $job($record->id, $tenant->id))->failed(null);
        }

        $this->inTenant($tenant, function () use ($approval, $done, $run, $sync) {
            $this->assertSame('failed', $approval->refresh()->status);
            $this->assertStringContainsString('may already have gone out', $approval->error);
            $this->assertSame('executed', $done->refresh()->status);
            $this->assertSame('failed', $run->refresh()->status);
            $this->assertSame('failed', $sync->refresh()->status);
            $this->assertSame(2, Alert::where('level', 'error')->count());
        });
        $this->as($user, $tenant)->postJson("/api/approvals/{$approval->id}/retry")->assertOk();
    }

    public function test_the_same_payment_is_not_recorded_twice_by_mistake(): void
    {
        [, $one] = $this->workspace('Shop one');
        [, $two] = $this->workspace('Shop two');
        $this->actingAs(Admin::firstOrCreate(['email' => 'a@example.com'], ['name' => 'A', 'password' => 'secret-secret']), 'admin');
        $pay = fn ($tenant, array $with = []) => $this->postJson("/api/admin/workspaces/{$tenant->id}/payments", $with + ['plan_id' => $tenant->plan_id, 'method' => 'upi', 'amount' => 999, 'currency' => 'INR', 'reference' => 'UPI-77', 'paid_on' => now()->toDateString(), 'cycle_start' => now()->toDateString(), 'cycle_end' => now()->addMonth()->toDateString()]);
        $credits = fn ($tenant, string $reference) => $this->postJson("/api/admin/workspaces/{$tenant->id}/topups", ['credits' => 10, 'method' => 'upi', 'amount' => 50, 'currency' => 'INR', 'reference' => $reference, 'paid_on' => now()->toDateString()]);

        $pay($one)->assertOk();
        $this->assertStringContainsString('the same amount and date', $pay($one, ['reference' => null])->assertStatus(422)->json('errors.again.0'));
        $this->assertStringContainsString('for Shop one', $pay($two, ['reference' => 'upi-77', 'amount' => 5])->assertStatus(422)->json('errors.again.0'));
        $credits($two, 'UPI-77')->assertStatus(422)->assertJsonValidationErrors('again');
        $credits($two, 'UPI-78')->assertOk();
        $pay($two, ['reference' => null])->assertOk(); // Another customer may well pay the same amount on the same day.
        $this->assertSame(2, Payment::acrossTenants()->count());

        $pay($one, ['again' => true])->assertOk();
        $id = Payment::acrossTenants()->max('id');
        $this->postJson("/api/admin/workspaces/{$one->id}/payments/{$id}/void", ['reason' => 'Twice'])->assertOk();
        $this->assertSame(3, Payment::acrossTenants()->count());
    }
}
