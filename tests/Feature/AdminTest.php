<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Platform\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PlatformSetting::query()->delete();
        Settings::apply();
        parent::tearDown();
    }

    private function admin(): Admin
    {
        return Admin::create(['name' => 'Root', 'email' => uniqid().'@example.com', 'password' => 'rootpass123']);
    }

    private function browser(): static
    {
        return $this->withHeader('Referer', config('app.url'));
    }

    public function test_the_two_sign_ins_do_not_accept_each_others_accounts(): void
    {
        $admin = $this->admin();
        [$user] = $this->workspace();
        $this->browser()->postJson('/api/login', ['email' => $admin->email, 'password' => 'rootpass123'])->assertUnprocessable();
        $this->browser()->postJson('/api/admin/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
        $this->assertGuest('web');
        $this->assertGuest('admin');

        $this->browser()->postJson('/api/admin/login', ['email' => $admin->email, 'password' => 'rootpass123'])->assertOk()->assertJsonPath('email', $admin->email)->assertJsonMissing(['password']);
        $this->assertAuthenticated('admin');
        $this->assertGuest('web');
        $this->browser()->getJson('/api/admin/overview')->assertOk();
    }

    public function test_every_admin_route_is_closed_to_tenant_users_and_guests(): void
    {
        [$owner, $tenant] = $this->workspace();
        $checked = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/admin/') || str_contains($route->uri(), 'admin/login')) {
                continue;
            }
            $uri = '/'.preg_replace(['/\{kind\}/', '/\{what\}/', '/\{\w+\??\}/'], [str_contains($route->uri(), '/legal/') ? 'terms' : 'ai', 'search', '1'], $route->uri());
            $this->assertSame(401, $this->browser()->as($owner, $tenant)->json($route->methods()[0], $uri)->status(), $uri);
            $checked++;
        }
        $this->assertGreaterThan(24, $checked);
    }

    public function test_an_admin_session_cannot_reach_tenant_data(): void
    {
        [, $tenant] = $this->workspace();
        $this->browser()->actingAs($this->admin(), 'admin')->withHeader('X-Tenant-Id', (string) $tenant->id);
        app('auth')->shouldUse('web');
        $this->getJson('/api/products')->assertUnauthorized();
    }

    public function test_deactivated_admins_are_signed_out_at_once(): void
    {
        $admin = $this->admin();
        $this->browser()->actingAs($admin, 'admin')->getJson('/api/admin/me')->assertOk();
        $admin->update(['active' => false]);
        $this->browser()->getJson('/api/admin/me')->assertUnauthorized();
        $this->browser()->postJson('/api/admin/login', ['email' => $admin->email, 'password' => 'rootpass123'])->assertUnprocessable();
    }

    public function test_settings_are_encrypted_applied_and_secrets_never_returned(): void
    {
        $this->browser()->actingAs($this->admin(), 'admin');
        $this->putJson('/api/admin/settings/etsy', ['values' => ['growvia.etsy.enabled' => true, 'growvia.etsy.client_id' => 'key-1', 'growvia.etsy.client_secret' => 'very-secret-value']])
            ->assertOk()->assertDontSee('very-secret-value');
        $this->assertSame('very-secret-value', config('growvia.etsy.client_secret'));
        $this->assertStringNotContainsString('very-secret', DB::table('platform_settings')->where('group', 'etsy')->value('values'));

        // Saving again without the secret keeps it, and unknown keys are ignored.
        $this->putJson('/api/admin/settings/etsy', ['values' => ['growvia.etsy.client_id' => 'key-2', 'app.key' => 'x']])->assertOk();
        $this->assertSame('very-secret-value', config('growvia.etsy.client_secret'));
        $this->assertNotSame('x', config('app.key'));
        $this->getJson('/api/admin/settings')->assertOk()->assertDontSee('very-secret-value');
        $this->getJson('/api/admin/activity')->assertDontSee('very-secret-value');

        $this->putJson('/api/admin/settings/billing', ['values' => ['growvia.billing.grace_days' => -1]])->assertUnprocessable()->assertSee('grace days');
        $this->putJson('/api/admin/settings/general', ['values' => ['growvia.admin_2fa' => true]])->assertUnprocessable();
    }

    public function test_closed_registration_still_allows_invitations_only(): void
    {
        $this->browser()->actingAs($this->admin(), 'admin')->putJson('/api/admin/settings/general', ['values' => ['growvia.registration_open' => false]])->assertOk();
        $this->browser()->postJson('/api/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-1234', 'workspace' => 'S'])->assertForbidden();
    }

    private function pay(Tenant $tenant, string $plan, string $start, string $end, array $more = [])
    {
        return $this->postJson("/api/admin/workspaces/{$tenant->id}/payments", $more + ['plan_id' => Plan::where('slug', $plan)->value('id'), 'method' => 'upi', 'amount' => 2999, 'currency' => 'INR', 'paid_on' => now()->toDateString(), 'cycle_start' => $start, 'cycle_end' => $end]);
    }

    public function test_a_recorded_payment_sets_plan_and_exact_cycle(): void
    {
        $this->travelTo('2027-01-10 06:00:00');
        [$owner, $tenant] = $this->workspace();
        $this->browser()->actingAs($this->admin(), 'admin');
        $this->pay($tenant, 'pro', '2027-01-05', '2027-02-19', ['reference' => 'UTR1'])->assertOk()
            ->assertJsonPath('subscription.status', 'active')->assertJsonPath('subscription.plan.slug', 'pro')->assertJsonPath('subscription.period_end', '2027-02-19T18:29:59.000000Z');
        $id = $this->inTenant($tenant, fn () => Payment::first()->id);

        // Correcting the cycle corrects the subscription.
        $this->putJson("/api/admin/workspaces/{$tenant->id}/payments/{$id}", ['plan_id' => Plan::where('slug', 'pro')->value('id'), 'method' => 'upi', 'amount' => 2999, 'currency' => 'INR', 'paid_on' => '2027-01-10', 'cycle_start' => '2027-01-05', 'cycle_end' => '2027-02-04'])
            ->assertOk()->assertJsonPath('subscription.period_end', '2027-02-04T18:29:59.000000Z');

        // Next cycle paid early: it starts by itself when the first one ends.
        $this->pay($tenant, 'starter', '2027-02-05', '2027-03-04', ['again' => true])->assertOk()->assertJsonPath('subscription.plan.slug', 'pro');
        $this->travelTo('2027-02-05 01:00:00');
        $this->artisan('growvia:tick');
        $this->assertSame('starter', $tenant->fresh()->plan->slug);

        // Members see the payments, and the change is in their activity log without a false actor.
        $this->as($owner, $tenant)->getJson('/api/workspace/billing')->assertOk()->assertJsonCount(2, 'payments')->assertJsonPath('subscription.status', 'active');
        $this->assertSame([null, 'Support'], $this->inTenant($tenant, fn () => [($log = AuditLog::where('action', 'billing.payment_recorded')->first())->actor_id, $log->actor_name]));
    }

    public function test_voiding_falls_back_and_payments_need_an_amount(): void
    {
        [, $tenant] = $this->workspace();
        $this->browser()->actingAs($this->admin(), 'admin');
        $today = now($tenant->timezone);
        $this->pay($tenant, 'growth', $today->toDateString(), $today->copy()->addDays(60)->toDateString())->assertOk();
        $this->pay($tenant, 'pro', $today->toDateString(), $today->copy()->addDays(30)->toDateString(), ['again' => true])->assertJsonPath('subscription.plan.slug', 'pro');
        $id = $this->inTenant($tenant, fn () => Payment::latest('id')->first()->id);
        $this->postJson("/api/admin/workspaces/{$tenant->id}/payments/{$id}/void", ['reason' => 'Bounced'])->assertOk()->assertJsonPath('subscription.plan.slug', 'growth')->assertJsonPath('subscription.status', 'active');
        $this->pay($tenant, 'pro', '2027-01-01', '2027-02-01', ['amount' => 0])->assertUnprocessable();
        $this->pay($tenant, 'pro', '2027-02-01', '2027-01-01')->assertUnprocessable();

        // A payment id of another workspace is not found.
        [, $other] = $this->workspace();
        $this->postJson("/api/admin/workspaces/{$other->id}/payments/{$id}/void", ['reason' => 'x'])->assertNotFound();
        $this->getJson('/api/admin/overview')->assertJsonPath('collected.0.payments', 1);
    }

    public function test_unpaid_workspaces_get_a_reminder_grace_and_then_read_only(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $status = fn () => $this->inTenant($tenant, fn () => Subscription::first()->status);
        $this->artisan('growvia:tick');
        Notification::assertNothingSent();
        $this->travel(8)->days();
        $this->artisan('growvia:tick');
        $this->artisan('growvia:tick');
        Notification::assertSentToTimes($owner, BillingNotice::class, 1);

        $this->travel(7)->days();
        $this->as($owner, $tenant)->postJson('/api/tasks', ['title' => 'T'])->assertSuccessful();
        $this->assertSame('past_due', $status());

        $this->travel(7)->days();
        $this->as($owner, $tenant)->postJson('/api/tasks', ['title' => 'T'])->assertStatus(402);
        $this->as($owner, $tenant)->getJson('/api/tasks')->assertOk();
        $this->as($owner, $tenant)->getJson('/api/workspace/export')->assertOk();
        $this->assertSame('expired', $status());

        app(Billing::class)->change($tenant, fn () => Payment::create(['plan_id' => $tenant->plan_id, 'amount' => 0, 'method' => 'complimentary', 'paid_on' => now(), 'cycle_start' => now()->subDay(), 'cycle_end' => now()->addMonth()]));
        $this->as($owner, $tenant)->postJson('/api/tasks', ['title' => 'T'])->assertSuccessful();
    }

    public function test_suspended_workspaces_are_closed(): void
    {
        [$owner, $tenant] = $this->workspace();
        $this->browser()->actingAs($this->admin(), 'admin')->postJson("/api/admin/workspaces/{$tenant->id}/status", ['status' => 'suspended'])->assertOk();
        $this->as($owner, $tenant)->getJson('/api/products')->assertForbidden();
    }

    public function test_two_step_sign_in_for_tenants_and_admins(): void
    {
        $engine = new Google2FA;
        [$user] = $this->workspace();
        foreach ([['web', '/api', $user, 'password'], ['admin', '/api/admin', $this->admin(), 'rootpass123']] as [$guard, $base, $account, $password]) {
            $this->browser()->actingAs($account, $guard);
            $this->postJson("{$base}/two-factor/start", ['password' => 'wrong'])->assertUnprocessable();
            $secret = $this->postJson("{$base}/two-factor/start", ['password' => $password])->assertOk()->json('secret');
            $this->postJson("{$base}/two-factor/confirm", ['code' => '000000x'])->assertUnprocessable();
            $code = $engine->getCurrentOtp($secret);
            $recovery = $this->postJson("{$base}/two-factor/confirm", ['code' => $code])->assertOk()->json('recovery_codes');
            $this->assertCount(8, $recovery);

            $login = function () use ($base, $guard, $account, $password) {
                auth($guard)->logout();
                $this->flushSession();
                app('auth')->shouldUse('web');
                $this->browser()->postJson("{$base}/login", ['email' => $account->email, 'password' => $password])->assertOk()->assertExactJson(['two_factor' => true]);
                $this->assertGuest($guard);
            };
            $login();
            $this->postJson("{$base}/login/code", ['code' => $code])->assertUnprocessable(); // Already used.
            $this->travel(31)->seconds();
            $next = $engine->oathTotp($secret, $engine->getTimestamp() + 1);
            $this->postJson("{$base}/login/code", ['code' => $next])->assertOk();
            $this->assertAuthenticated($guard);

            $login();
            $this->postJson("{$base}/login/code", ['code' => $recovery[0]])->assertOk();
            $login();
            $this->postJson("{$base}/login/code", ['code' => $recovery[0]])->assertUnprocessable();
            foreach (range(1, 8) as $i) {
                $this->postJson("{$base}/login/code", ['code' => 'nope']);
            }
            $this->postJson("{$base}/login/code", ['code' => $recovery[1]])->assertUnprocessable()->assertSee('Too many');
            auth($guard)->logout();
            $this->flushSession();
            Cache::flush(); // The per-address limit would otherwise count both rounds.
            $this->travelBack();
        }
        $this->assertStringNotContainsString('two_factor_secret', User::find($user->id)->toJson());
    }

    public function test_plans_can_be_changed_and_apply_to_limits(): void
    {
        $this->browser()->actingAs($this->admin(), 'admin');
        $growth = Plan::where('slug', 'growth')->first();
        $body = ['name' => 'Growth', 'price_inr' => 3499, 'limits' => ['stores' => 4, 'ai_credits' => 1, 'ai_daily' => 0, 'leads' => 1, 'workflows' => 1, 'members' => 1, 'workspaces' => 0, 'white_label' => 0]];
        $this->putJson("/api/admin/plans/{$growth->id}", $body)->assertOk();
        $this->assertSame(4, $growth->fresh()->limits['stores']);
        $this->putJson("/api/admin/plans/{$growth->id}", $body + ['active' => false])->assertUnprocessable();
        $this->postJson('/api/admin/plans', ['name' => 'Growth'] + $body)->assertOk()->assertJsonCount(5);
    }
}
