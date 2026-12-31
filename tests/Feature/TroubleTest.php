<?php

namespace Tests\Feature;

use App\Approvals\Approvals;
use App\Channels\Channels;
use App\Models\Alert;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Store;
use App\Notifications\ConnectionBroken;
use App\Notifications\ConnectionEnding;
use App\Platform\Trouble;
use App\Stores\Stores;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TroubleTest extends TestCase
{
    use RefreshDatabase;

    private const PLACES = [['id' => 'P1', 'name' => 'Asha Page', 'token' => 't'], ['id' => 'P2', 'name' => 'Other Page', 'token' => 't']];

    private function woo($tenant): Store
    {
        return $this->inTenant($tenant, fn () => app(Stores::class)->connect('woocommerce', 'Shop', 'https://shop.example', ['credentials' => ['consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1', 'webhook_secret' => 'whsec']]));
    }

    private function alerts($tenant): array
    {
        return $this->inTenant($tenant, fn () => Alert::orderBy('id')->pluck('message')->all());
    }

    public function test_a_shop_that_does_not_answer_is_told_once_and_mailed_after_a_day(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $store = $this->woo($tenant);
        $up = false;
        Http::fake(function () use (&$up) {
            return $up ? Http::response([]) : Http::response([], 403);
        });
        foreach (range(1, 5) as $hour) {
            $this->artisan('growvia:tick --sync');
            $this->travel(1)->hours();
        }
        $this->assertCount(1, $this->alerts($tenant));
        Notification::assertNothingSentTo($owner);

        $this->travel(20)->hours();
        $this->artisan('growvia:tick --sync');
        $this->artisan('growvia:tick --sync');
        Notification::assertSentToTimes($owner, ConnectionBroken::class, 1);

        $up = true;
        $this->travel(1)->hours();
        $this->artisan('growvia:tick --sync');
        $this->assertSame('Shop works again.', last($this->alerts($tenant)));
        $this->assertCount(2, $this->alerts($tenant));
        $this->inTenant($tenant, fn () => $this->assertSame('healthy', $store->integration->fresh()->health));
    }

    public function test_a_shop_is_not_called_healthy_while_its_orders_are_refused(): void
    {
        [, $tenant] = $this->workspace();
        $this->woo($tenant);
        Http::fake(fn ($r) => str_contains($r->url(), '/orders') ? Http::response([], 403) : Http::response([]));
        foreach (range(1, 4) as $hour) {
            $this->artisan('growvia:tick --sync');
            $this->travel(1)->hours();
        }
        $this->assertCount(1, $this->alerts($tenant));
    }

    /** A planned post for the second page, whose account breaks before it is time. */
    private function planned($tenant): array
    {
        return $this->inTenant($tenant, function () {
            $account = ChannelAccount::create(['provider' => 'meta', 'external_id' => 'x', 'name' => 'Asha', 'credentials' => ['access_token' => 'tok'], 'options' => ['publish' => self::PLACES], 'selected' => ['publish' => 'P1']]);
            $item = ContentItem::create(['type' => 'social_caption', 'channel' => 'Facebook', 'title' => 'New runner', 'body' => 'Hello', 'status' => 'draft', 'scheduled_at' => now()->addHours(3), 'destination' => ['account_id' => $account->id, 'target' => 'P2']]);
            $approvals = app(Approvals::class);
            $approval = $approvals->decide($approvals->request($item), true);
            $this->assertSame('scheduled', $item->fresh()->status);

            return [$account, $approval];
        });
    }

    public function test_planned_posts_wait_for_a_broken_account_and_go_to_the_approved_place(): void
    {
        Notification::fake();
        config(['growvia.meta.client_id' => 'id', 'growvia.meta.client_secret' => 'sec', 'growvia.meta.enabled' => true]);
        [$owner, $tenant] = $this->workspace();
        [$account, $approval] = $this->planned($tenant);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Bad token', 'code' => 190]], 400)]);
        $this->travel(4)->hours();
        $this->artisan('growvia:tick'); // The post itself finds out that the account is broken.
        $this->artisan('growvia:tick --sync');
        $status = fn () => $this->inTenant($tenant, fn () => Approval::find($approval->id)->status);
        $this->assertSame('waiting', $status());
        $this->assertStringStartsWith('Facebook needs to be connected again', $this->alerts($tenant)[0]);
        $this->assertCount(1, $this->alerts($tenant));
        $mail = Notification::sent($owner, ConnectionBroken::class)->sole();
        $this->assertStringContainsString('One approved text waits', (string) $mail->toMail($owner)->render());
        $this->as($owner, $tenant)->getJson('/api/notices')->assertJsonPath('broken.0.provider', 'meta');

        $this->inTenant($tenant, function () use ($account, $approval) {
            $account->refresh()->update(['status' => 'connected'] + Trouble::FINE);
            $this->assertSame(1, app(Approvals::class)->release('meta'));
            $kept = Approval::find($approval->id);
            $this->assertSame('P2', $kept->payload['target']);
            $this->assertTrue(now()->lt($kept->payload['publish_at']));
        });
        $this->as($owner, $tenant)->getJson('/api/notices')->assertJsonCount(0, 'broken');
    }

    public function test_a_sign_in_that_ends_soon_is_announced_once(): void
    {
        Notification::fake();
        [$owner, $tenant] = $this->workspace();
        $this->inTenant($tenant, function () {
            foreach (['meta' => null, 'google' => 'r'] as $provider => $refresh) {
                ChannelAccount::create(['provider' => $provider, 'external_id' => 'x', 'name' => 'Asha', 'credentials' => ['access_token' => 'tok', 'refresh_token' => $refresh], 'expires_at' => now()->addDays(9), 'synced_at' => now()->addYear()]);
            }
        });
        $this->artisan('growvia:tick --sync');
        Notification::assertNothingSentTo($owner);
        $this->travel(3)->days();
        $this->artisan('growvia:tick --sync');
        $this->artisan('growvia:tick --sync');
        Notification::assertSentToTimes($owner, ConnectionEnding::class, 1);
        $this->assertStringContainsString('Facebook ends its connection on', $this->alerts($tenant)[0]);
        // When it does end, it is still told as a broken connection.
        config(['growvia.meta.client_id' => 'id', 'growvia.meta.client_secret' => 'sec', 'growvia.meta.enabled' => true]);
        $this->travel(7)->days();
        $this->inTenant($tenant, function () {
            $account = ChannelAccount::where('provider', 'meta')->first();
            $account->update(['selected' => ['ads' => '1']]);
            app(Channels::class)->sync($account);
            $this->assertSame('needs_reconnect', $account->fresh()->status);
        });
        $this->artisan('growvia:tick --sync');
        Notification::assertSentToTimes($owner, ConnectionBroken::class, 1);
    }

    public function test_a_waiting_post_never_goes_to_a_place_nobody_approved(): void
    {
        [, $tenant] = $this->workspace();
        [$account, $approval] = $this->planned($tenant);
        $this->inTenant($tenant, function () use ($account, $approval) {
            $account->delete();
            app(Approvals::class)->execute($approval->fresh());
            $this->assertSame('waiting', $approval->fresh()->status);
            $this->assertSame(0, app(Approvals::class)->release('meta'));
            ChannelAccount::create(['provider' => 'meta', 'external_id' => 'y', 'name' => 'Someone', 'credentials' => ['access_token' => 'tok'], 'options' => ['publish' => [['id' => 'P9', 'name' => 'New Page']]], 'selected' => ['publish' => 'P9']]);
            app(Approvals::class)->release('meta');
            $this->assertSame('failed', $approval->fresh()->status);
            $this->assertStringContainsString('Other Page is not part of the account', $approval->fresh()->error);
        });
    }
}
