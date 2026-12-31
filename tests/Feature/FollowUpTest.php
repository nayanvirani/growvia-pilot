<?php

namespace Tests\Feature;

use App\Leads\Leads;
use App\Models\Admin;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\CreditTopup;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Task;
use App\Models\User;
use App\Notifications\PaymentReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Receipts for payments collected by hand, and what happens with a company after the first message. */
class FollowUpTest extends TestCase
{
    use RefreshDatabase;

    private function lead($tenant, string $company = 'Gift House'): Lead
    {
        return $this->inTenant($tenant, fn () => app(Leads::class)->add(['company' => $company, 'country' => 'Germany'], 'https://directory.example/'.md5($company), 'manual'));
    }

    private function admin(): Admin
    {
        return Admin::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => 'secret-123']);
    }

    public function test_sending_a_message_moves_the_company_on_and_plans_one_reminder(): void
    {
        $this->travelTo('2027-02-01 20:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'Asia/Kolkata']); // Already 2 February there.
        $lead = $this->lead($tenant);
        $this->as($user, $tenant)->postJson("/api/leads/{$lead->id}/message", ['follow_up' => true])->assertUnprocessable();
        $item = $this->as($user, $tenant)->postJson("/api/leads/{$lead->id}/message")->assertCreated()->json('message.id');
        $this->as($user, $tenant)->postJson("/api/content/{$item}/send")->assertOk();
        $this->as($user, $tenant)->postJson('/api/approvals/'.$this->inTenant($tenant, fn () => Approval::sole()->id), ['approve' => true])->assertOk();
        $task = $this->inTenant($tenant, fn () => Task::where('type', 'outreach')->sole());
        $this->assertSame($lead->id, $task->lead_id);

        $this->as($user, $tenant)->patchJson("/api/tasks/{$task->id}", ['status' => 'done'])->assertOk();
        $page = $this->as($user, $tenant)->getJson("/api/leads/{$lead->id}")->assertOk()->assertJsonPath('status', 'contacted')->assertJsonPath('follow_up_on', '2027-02-09')->json();
        $this->assertSame(['status', 'message'], array_column($page['events'], 'type'));
        $this->assertSame($user->name, $page['events'][0]['user']['name']);

        $this->as($user, $tenant)->getJson('/api/leads?follow_up=due')->assertJsonPath('total', 0);
        $this->as($user, $tenant)->getJson('/api/leads?follow_up=planned')->assertJsonPath('total', 1);
        $this->travelTo('2027-02-09 06:00:00');
        $this->assertStringStartsWith('2027-02-09', $this->as($user, $tenant)->getJson('/api/leads?follow_up=due')->assertJsonPath('total', 1)->json('data.0.follow_up_on'));

        // A reminder refers to the first message. Once it was followed up, nobody is chased by the app again.
        $this->as($user, $tenant)->postJson("/api/leads/{$lead->id}/message", ['follow_up' => true])->assertCreated();
        $this->assertStringStartsWith('Re: ', $this->inTenant($tenant, fn () => ContentItem::latest('id')->first()->title));
        $reminder = $this->inTenant($tenant, fn () => Task::where('type', 'follow_up')->sole());
        $this->as($user, $tenant)->patchJson("/api/tasks/{$reminder->id}", ['status' => 'done'])->assertOk();
        $this->as($user, $tenant)->getJson("/api/leads/{$lead->id}")->assertJsonPath('follow_up_on', null)->assertJsonPath('events.0.type', 'follow_up');
    }

    public function test_an_answer_ends_the_reminder_and_people_can_change_it(): void
    {
        [$user, $tenant] = $this->workspace();
        $lead = $this->lead($tenant);
        $url = "/api/leads/{$lead->id}";
        $this->as($user, $tenant)->patchJson($url, ['status' => 'contacted'])->assertOk();
        $day = now()->addDays(20)->toDateString();
        $this->as($user, $tenant)->putJson("{$url}/follow-up", ['due_on' => $day])->assertOk()->assertJsonPath('follow_up_on', $day);
        $this->assertSame(1, $this->inTenant($tenant, fn () => Task::count()));
        $this->as($user, $tenant)->putJson("{$url}/follow-up", ['due_on' => '2020-01-01'])->assertUnprocessable();
        $this->as($user, $tenant)->postJson("{$url}/events", ['type' => 'call', 'text' => 'Wants samples'])->assertCreated()->assertJsonPath('events.0.text', 'Wants samples');
        $this->as($user, $tenant)->postJson("{$url}/events", ['type' => 'call'])->assertUnprocessable();
        $this->as($user, $tenant)->patchJson($url, ['status' => 'replied'])->assertOk()->assertJsonPath('follow_up_on', null);

        $this->as($user, $tenant)->putJson("{$url}/follow-up", ['due_on' => $day])->assertOk();
        $this->as($user, $tenant)->postJson('/api/leads/many', ['ids' => [$lead->id], 'status' => 'suppressed'])->assertJsonPath('changed', 1);
        $this->assertSame(0, $this->inTenant($tenant, fn () => Task::count()));
        $this->as($user, $tenant)->putJson("{$url}/follow-up", ['due_on' => $day])->assertUnprocessable();

        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->postJson("{$url}/events", ['type' => 'note', 'text' => 'x'])->assertNotFound();
        $tenant->users()->attach($other, ['role' => 'analyst']);
        $this->as($other, $tenant)->putJson("{$url}/follow-up", ['due_on' => null])->assertForbidden();
        $this->inTenant($tenant, fn () => $lead->fresh()->delete());
        $this->assertSame(0, $this->inTenant($tenant, fn () => LeadEvent::count()));
    }

    public function test_a_recorded_payment_brings_a_receipt(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace();
        $admin = $this->admin();
        config(['growvia.billing.receipt_from' => "Growvia\nGSTIN 24X"]);
        $body = ['plan_id' => Plan::where('slug', 'growth')->value('id'), 'method' => 'upi', 'amount' => 2999, 'currency' => 'INR', 'reference' => 'UPI-1', 'paid_on' => now()->toDateString(), 'cycle_start' => now()->toDateString(), 'cycle_end' => now()->addMonth()->toDateString(), 'note' => 'Private remark'];
        $this->actingAs($admin, 'admin')->postJson("/api/admin/workspaces/{$tenant->id}/payments", $body)->assertOk();
        $this->actingAs($admin, 'admin')->postJson("/api/admin/workspaces/{$tenant->id}/payments", ['method' => 'complimentary', 'amount' => 0, 'cycle_start' => now()->addMonths(2)->toDateString(), 'cycle_end' => now()->addMonths(3)->toDateString()] + $body)->assertOk();
        $this->actingAs($admin, 'admin')->postJson("/api/admin/workspaces/{$tenant->id}/topups", ['credits' => 500, 'method' => 'cash', 'amount' => 900, 'currency' => 'INR', 'paid_on' => now()->toDateString()])->assertOk();
        Notification::assertSentToTimes($user, PaymentReceived::class, 2);
        [$paid, $free, $credits] = $this->inTenant($tenant, fn () => [Payment::oldest('id')->first(), Payment::latest('id')->first(), CreditTopup::sole()]);
        $mail = (string) $this->inTenant($tenant, fn () => new PaymentReceived('Shop', $paid->load('plan')))->toMail($user)->render();
        $this->assertStringContainsString('INR 2,999.00', $mail);
        $this->assertStringContainsString("/settings/plan/receipt/payment/{$paid->id}", $mail);

        $this->as($user, $tenant)->patchJson('/api/workspace', ['billing_details' => "Shop Ltd\nGSTIN 27Y"])->assertSuccessful();
        $url = "/api/workspace/receipts/payment/{$paid->id}";
        $this->as($user, $tenant)->getJson($url)->assertOk()->assertJson(['from' => "Growvia\nGSTIN 24X", 'to' => "Shop Ltd\nGSTIN 27Y", 'amount' => '2999.00', 'reference' => 'UPI-1', 'voided' => false])->assertDontSee('Private remark');
        $this->as($user, $tenant)->getJson("/api/workspace/receipts/credits/{$credits->id}")->assertOk()->assertJsonPath('item', '500 extra AI credits');
        $this->as($user, $tenant)->getJson("/api/workspace/receipts/payment/{$free->id}")->assertNotFound();
        $this->as($user, $tenant)->getJson('/api/workspace/receipts/other/1')->assertNotFound();
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->getJson($url)->assertNotFound();

        foreach (['marketer', 'analyst', 'readonly'] as $role) {
            $colleague = User::factory()->create();
            $tenant->users()->attach($colleague->id, ['role' => $role]);
            $this->as($colleague, $tenant)->getJson($url)->assertForbidden();
            $this->as($colleague, $tenant)->getJson('/api/workspace/billing')->assertOk()->assertJsonPath('payments', [])->assertJsonPath('topups', [])->assertJsonPath('billing_details', null)->assertDontSee('UPI-1');
        }

        $this->actingAs($admin, 'admin')->postJson("/api/admin/workspaces/{$tenant->id}/payments/{$paid->id}/void", ['reason' => 'Wrong'])->assertOk();
        $this->as($user, $tenant)->getJson($url)->assertNotFound();
        $this->actingAs($admin, 'admin')->getJson("/api/admin/workspaces/{$tenant->id}/receipts/payment/{$paid->id}")->assertOk()->assertJsonPath('voided', true);
    }
}
