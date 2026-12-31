<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Alert;
use App\Models\Contact;
use App\Models\CreditTopup;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\ConfirmNewEmail;
use App\Notifications\EmailChanged;
use App\Notifications\PlatformNotice;
use App\Notifications\RequestAnswered;
use App\Notifications\VerifyEmail;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Requests to support, the own profile and search. */
class SupportTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): Admin
    {
        return Admin::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'secret-pass-1']);
    }

    /** Another browser, so nobody is signed in yet. */
    private function browser(): static
    {
        app(TenantContext::class)->set(null);
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();

        return $this;
    }

    private function claim(array $more = []): array
    {
        return $more + ['kind' => 'payment', 'plan_id' => Plan::where('slug', 'growth')->value('id'), 'months' => 3, 'amount' => 8997, 'currency' => 'INR', 'method' => 'upi', 'reference' => 'UPI-77', 'paid_on' => now()->toDateString()];
    }

    public function test_a_reported_payment_is_recorded_and_answered_in_one_step(): void
    {
        Notification::fake();
        $admin = $this->admin();
        [$owner, $tenant] = $this->workspace();
        $id = $this->as($owner->fresh(), $tenant)->postJson('/api/requests', $this->claim())->assertCreated()->json('id');
        Notification::assertSentTo($admin, PlatformNotice::class);
        // Reporting a payment never changes the plan by itself.
        $this->assertSame(0, Payment::acrossTenants()->count());

        $this->browser()->actingAs($admin, 'admin');
        $this->getJson('/api/admin/requests')->assertOk()->assertJsonPath('data.0.reference', 'UPI-77')->assertJsonPath('data.0.workspace', $tenant->name);
        $this->getJson('/api/admin/overview')->assertJsonPath('requests', 1);
        $this->postJson("/api/admin/workspaces/{$tenant->id}/payments", [
            'plan_id' => $this->claim()['plan_id'], 'method' => 'upi', 'amount' => 8997, 'currency' => 'INR', 'reference' => 'UPI-77', 'paid_on' => now()->toDateString(),
            'cycle_start' => now()->toDateString(), 'cycle_end' => now()->addMonths(3)->toDateString(), 'note' => 'late payer', 'request_id' => $id,
        ])->assertOk()->assertJsonCount(0, 'requests')->assertJsonPath('payments.0.note', 'late payer');

        $this->assertSame('done', SupportRequest::acrossTenants()->find($id)->status);
        Notification::assertSentTo($owner, RequestAnswered::class);
        $this->assertTrue(Alert::acrossTenants()->where('tenant_id', $tenant->id)->where('link', '/help')->exists());
        $this->as($owner->fresh(), $tenant)->getJson('/api/requests')->assertJsonPath('requests.0.status', 'done')->assertJsonMissingPath('requests.0.answered_by');
    }

    public function test_a_request_is_answered_once_and_only_in_its_own_workspace(): void
    {
        Notification::fake();
        $admin = $this->admin();
        [$owner, $tenant] = $this->workspace();
        [$other, $second] = $this->workspace('Other');
        $id = $this->as($owner->fresh(), $tenant)->postJson('/api/requests', ['kind' => 'question', 'message' => 'Where is my shop?'])->assertCreated()->json('id');
        $this->as($other, $second)->getJson('/api/requests')->assertJsonCount(0, 'requests');

        $this->browser()->postJson("/api/admin/requests/{$id}/answer", ['answer' => 'x'])->assertUnauthorized();
        $this->browser()->actingAs($admin, 'admin');
        // A number from another workspace closes nothing.
        $this->postJson("/api/admin/workspaces/{$second->id}/topups", ['credits' => 5, 'method' => 'complimentary', 'amount' => 0, 'currency' => 'INR', 'paid_on' => now()->toDateString(), 'request_id' => $id])->assertOk();
        $this->assertSame('open', SupportRequest::acrossTenants()->find($id)->status);
        $this->postJson("/api/admin/requests/{$id}/answer", ['answer' => 'Under Integrations.'])->assertNoContent();
        $this->postJson("/api/admin/requests/{$id}/answer", ['answer' => 'Again'])->assertStatus(409);
        Notification::assertSentToTimes($owner, RequestAnswered::class, 1);
    }

    public function test_who_may_ask_for_what(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $marketer = User::factory()->create();
        $tenant->users()->attach($marketer->id, ['role' => 'marketer']);
        $this->as($owner->fresh(), $tenant)->postJson('/api/requests', $this->claim())->assertCreated();
        $this->as($marketer, $tenant)->postJson('/api/requests', $this->claim())->assertForbidden();
        $this->as($marketer, $tenant)->postJson('/api/requests', ['kind' => 'question', 'message' => 'Hi'])->assertCreated();
        $this->as($marketer, $tenant)->getJson('/api/requests')->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.kind', 'question')->assertJsonCount(0, 'plans');
        $this->as($owner->fresh(), $tenant)->getJson('/api/requests')->assertJsonCount(2, 'requests');
        $this->as($owner->fresh(), $tenant)->postJson('/api/requests', $this->claim(['method' => 'complimentary', 'reference' => '']))->assertJsonValidationErrors(['method', 'reference']);

        // A read-only workspace must still be able to say that it has paid, and nothing else.
        DB::table('subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'expired', 'next_change_at' => null]);
        $this->as($owner->fresh(), $tenant)->postJson('/api/requests', $this->claim())->assertCreated();
        $this->as($owner->fresh(), $tenant)->postJson('/api/tasks', ['title' => 'x'])->assertStatus(402);

        $tenant->update(['parent_id' => $this->workspace('Agency')[1]->id]);
        $this->as($owner->fresh(), $tenant)->postJson('/api/requests', ['kind' => 'question', 'message' => 'Hi'])->assertStatus(422);
    }

    public function test_private_payment_notes_never_reach_the_workspace(): void
    {
        [$owner, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            $same = ['amount' => 1, 'currency' => 'INR', 'method' => 'cash', 'paid_on' => now(), 'note' => 'SECRET-NOTE'];
            Payment::create($same + ['plan_id' => Plan::value('id'), 'cycle_start' => now(), 'cycle_end' => now()->addMonth()]);
            CreditTopup::create($same + ['credits' => 5]);
        });
        $export = $this->as($owner->fresh(), $tenant)->get('/api/workspace/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('"payments":[{', $export);
        $this->assertStringNotContainsString('SECRET-NOTE', $export);
        $this->assertStringNotContainsString('SECRET-NOTE', $this->getJson('/api/workspace/billing')->assertOk()->content());
    }

    public function test_a_confirmed_address_changes_only_after_the_new_one_is_confirmed(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $old = $owner->email;
        $this->as($owner->fresh(), $tenant)->putJson('/api/profile', ['name' => 'New Name', 'email' => 'New@Example.com'])->assertJsonValidationErrors('current');
        $this->putJson('/api/profile', ['name' => 'New Name', 'email' => 'New@Example.com', 'current' => 'wrong'])->assertJsonValidationErrors('current');
        $this->putJson('/api/profile', ['name' => 'New Name', 'email' => 'New@Example.com', 'current' => 'password'])->assertOk()->assertJsonPath('user.email', $old)->assertJsonPath('user.pending_email', 'new@example.com');
        Notification::assertSentOnDemand(ConfirmNewEmail::class, fn ($n, $c, AnonymousNotifiable $to) => $to->routes['mail'] === 'new@example.com');

        DB::table('password_reset_tokens')->insert(['email' => $old, 'token' => 'x', 'created_at' => now()]);
        $link = fn (int $id, string $email) => URL::temporarySignedRoute('email.confirm', now()->addHour(), ['id' => $id, 'hash' => sha1($email)]);
        $this->get($link($owner->id, 'else@example.com'))->assertForbidden();
        $this->actingAs(User::factory()->create(), 'web')->get($link($owner->id, 'new@example.com'))->assertForbidden();
        $this->actingAs($owner->fresh(), 'web')->get("/confirm-email/{$owner->id}/".sha1('new@example.com'))->assertForbidden();
        $this->get($link($owner->id, 'new@example.com'))->assertRedirect('/settings/sign-in');
        $this->assertSame(['new@example.com', null], [$owner->fresh()->email, $owner->fresh()->pending_email]);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Notification::assertSentOnDemand(EmailChanged::class, fn ($n, $c, AnonymousNotifiable $to) => $to->routes['mail'] === $old);
        // The link works once.
        $this->actingAs($owner->fresh(), 'web')->get($link($owner->id, 'new@example.com'))->assertForbidden();
    }

    public function test_an_address_taken_meanwhile_is_refused_and_a_typing_mistake_can_be_corrected(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $this->as($owner->fresh(), $tenant)->putJson('/api/profile', ['name' => 'N', 'email' => 'free@example.com', 'current' => 'password'])->assertOk();
        User::factory()->create(['email' => 'free@example.com']);
        $this->actingAs($owner->fresh(), 'web')->get(URL::temporarySignedRoute('email.confirm', now()->addHour(), ['id' => $owner->id, 'hash' => sha1('free@example.com')]))->assertStatus(409);
        $this->putJson('/api/profile', ['name' => 'N', 'email' => 'free@example.com', 'current' => 'password'])->assertJsonValidationErrors('email');

        $typo = User::factory()->unverified()->create(['email' => 'typo@exmaple.com']);
        $this->actingAs($typo, 'web')->putJson('/api/profile', ['name' => 'N', 'email' => 'right@example.com', 'current' => 'password'])->assertOk()->assertJsonPath('user.email', 'right@example.com')->assertJsonPath('user.verified', false);
        Notification::assertSentTo($typo, VerifyEmail::class);
    }

    public function test_search_finds_only_what_the_person_may_see(): void
    {
        [$owner, $tenant] = $this->workspace();
        [, $other] = $this->workspace('Other');
        $lead = fn (string $name) => fn () => [Lead::create(['company' => $name, 'dedupe_key' => $name]), Contact::create(['email' => 'linen@'.strtolower($name).'.example', 'status' => 'subscribed'])];
        $this->inTenant($tenant, $lead('LinenHouse'));
        $this->inTenant($other, $lead('LinenSecret'));
        $found = $this->as($owner->fresh(), $tenant)->getJson('/api/search?q=linen')->assertOk()->json();
        $this->assertSame(['LinenHouse', 'linen@linenhouse.example'], array_column($found, 'title'));
        $this->getJson('/api/search?q=l')->assertStatus(422);
        $this->getJson('/api/search?q='.urlencode("%' OR 1=1 --"))->assertOk()->assertExactJson([]);

        $analyst = User::factory()->create();
        $tenant->users()->attach($analyst->id, ['role' => 'analyst']);
        $this->assertSame(['Companies'], array_column($this->as($analyst, $tenant)->getJson('/api/search?q=linen')->json(), 'group'));
    }
}
