<?php

namespace Tests\Feature;

use App\Channels\MailchimpChannel;
use App\Jobs\MailAnnouncement;
use App\Leads\Leads;
use App\Models\Admin;
use App\Models\Alert;
use App\Models\Announcement;
use App\Models\Approval;
use App\Models\Campaign;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Notifications\News;
use App\Workflows\WorkflowEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Announcements, customer groups, campaign dates and targets, and trying an automation. */
class ReachTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): static
    {
        return $this->actingAs(Admin::firstOrCreate(['email' => 'boss@example.com'], ['name' => 'Boss', 'password' => 'secret-123']), 'admin');
    }

    private function news(array $more = []): array
    {
        return $more + ['title' => 'Maintenance', 'body' => "Sunday at 10.\nTen minutes.", 'tone' => 'wait', 'ends_on' => now()->addDays(3)->toDateString(), 'link' => '/help', 'email' => false];
    }

    public function test_an_announcement_reaches_the_right_workspaces_until_each_person_closes_it(): void
    {
        [$user, $tenant] = $this->workspace();
        [$other, $theirs] = $this->workspace('Other');
        $colleague = User::factory()->create();
        $tenant->users()->attach($colleague, ['role' => 'marketer']);
        $plan = Plan::where('id', '!=', $tenant->plan_id)->value('id');
        DB::table('subscriptions')->where('tenant_id', $theirs->id)->update(['plan_id' => $plan, 'trial_plan_id' => $plan]);
        $theirs->update(['plan_id' => $plan]);
        [$clientUser, $client] = $this->workspace('Client');
        $client->update(['parent_id' => $tenant->id]);

        $id = $this->admin()->postJson('/api/admin/announcements', $this->news(['plan_ids' => [$tenant->plan_id]]))->assertCreated()->json('id');
        $titles = fn ($u, $t) => array_column($this->as($u, $t)->getJson('/api/notices')->assertOk()->json('news'), 'title');
        $this->assertSame(['Maintenance'], $titles($user, $tenant));
        $this->assertSame([], $titles($other, $theirs));
        $this->assertSame([], $titles($clientUser, $client));
        $this->as($other, $theirs)->postJson("/api/news/{$id}/read")->assertNotFound();

        // Closing works in a read-only workspace too, and only for this person.
        DB::table('subscriptions')->where('tenant_id', $tenant->id)->update(['status' => 'expired', 'period_end' => now()->subMonths(2), 'next_change_at' => null]);
        $this->as($user, $tenant)->postJson("/api/news/{$id}/read")->assertNoContent();
        $this->as($user, $tenant)->postJson("/api/news/{$id}/read")->assertNoContent();
        $this->assertSame([], $titles($user, $tenant));
        $this->assertSame(['Maintenance'], $titles($colleague, $tenant));
        $this->as($user, $tenant)->getJson('/api/news')->assertJsonPath('0.title', 'Maintenance')->assertJsonMissingPath('0.admin_id');
        $this->admin()->getJson('/api/admin/announcements')->assertJsonPath('page.data.0.readers_count', 1);

        $this->admin()->putJson("/api/admin/announcements/{$id}", $this->news(['title' => 'Moved']))->assertOk();
        $this->assertSame(['Moved'], $titles($colleague, $tenant));
        $this->assertSame([$tenant->plan_id], Announcement::sole()->plan_ids);
        $this->admin()->postJson("/api/admin/announcements/{$id}/withdraw")->assertNoContent();
        $this->assertSame([], $titles($colleague, $tenant));
        $this->admin()->putJson("/api/admin/announcements/{$id}", $this->news())->assertConflict();

        $this->admin()->postJson('/api/admin/announcements', $this->news())->assertCreated();
        $this->assertSame(['Maintenance'], $titles($other, $theirs));
        $this->travel(5)->days();
        $this->assertSame([], $titles($other, $theirs));
        foreach (['javascript:alert(1)', '//evil.example', 'http://plain.example', '/\\evil.example'] as $link) {
            $this->admin()->postJson('/api/admin/announcements', $this->news(['link' => $link]))->assertJsonValidationErrors('link');
        }
        auth('admin')->logout();
        $this->as($user, $tenant)->postJson('/api/admin/announcements', $this->news())->assertUnauthorized();
    }

    public function test_an_announcement_is_mailed_once_to_owners_and_admins(): void
    {
        Notification::fake();
        [$user, $tenant] = $this->workspace();
        [, $second] = $this->workspace('Second');
        $second->users()->attach($user, ['role' => 'admin']);
        $marketer = User::factory()->create();
        $tenant->users()->attach($marketer, ['role' => 'marketer']);
        $this->admin()->getJson('/api/admin/announcements/reach')->assertExactJson(['workspaces' => 2, 'people' => 2]);
        $id = $this->admin()->postJson('/api/admin/announcements', $this->news(['email' => true]))->assertCreated()->json('id');
        (new MailAnnouncement($id))->handle();
        Notification::assertSentToTimes($user, News::class, 1);
        Notification::assertNotSentTo($marketer, News::class);
        $news = Announcement::sole();
        $this->assertSame(2, $news->emailed);
        $mail = (new News($news))->toMail($user);
        $this->assertSame(['Sunday at 10.', 'Ten minutes.'], $mail->introLines);
        $this->assertSame(url('/help'), $mail->actionUrl);
        $news->update(['withdrawn_at' => now()]);
        $this->assertFalse((new News($news))->shouldSend());
    }

    public function test_customers_can_be_added_changed_grouped_and_exported(): void
    {
        [$user, $tenant] = $this->workspace();
        $add = fn (array $c) => $this->as($user, $tenant)->postJson('/api/customers', $c + ['agreed' => true, 'orders' => 0]);
        $anna = $add(['email' => ' Anna@Example.com', 'name' => '=Anna', 'country' => 'DE', 'orders' => 3])->assertCreated()->assertJsonPath('email', 'anna@example.com')->json('id');
        $add(['email' => 'ANNA@example.com'])->assertJsonValidationErrors('email');
        $add(['email' => 'ravi@example.com', 'country' => 'IN', 'orders' => 1])->assertCreated();
        $add(['email' => 'mia@example.com', 'country' => 'DE', 'agreed' => false])->assertCreated()->assertJsonPath('status', 'no_consent');
        $list = fn (string $q) => array_column($this->as($user, $tenant)->getJson("/api/customers?{$q}")->assertOk()->json('page.data'), 'email');
        $this->assertSame(['mia@example.com', 'anna@example.com'], $list('country=DE'));
        $this->assertSame(['anna@example.com'], $list('country=DE&orders=repeat'));
        $this->assertSame(['ravi@example.com'], $list('orders=once'));
        $this->assertSame(['mia@example.com'], $list('orders=none'));

        $csv = $this->as($user, $tenant)->get('/api/customers/export?country=DE&status=subscribed')->assertOk()->streamedContent();
        $this->assertStringContainsString("anna@example.com,'=Anna,DE,yes,3", $csv);
        $this->assertStringNotContainsString('mia@', $csv);

        // Taking the tick away means no, and nothing here brings it back.
        $url = "/api/customers/{$anna}";
        $body = ['email' => 'anna@example.com', 'orders' => 4];
        $this->as($user, $tenant)->putJson($url, $body + ['agreed' => false])->assertOk()->assertJsonPath('status', 'unsubscribed');
        $this->as($user, $tenant)->putJson($url, $body + ['agreed' => true])->assertOk()->assertJsonPath('status', 'unsubscribed')->assertJsonPath('consent_at', null);

        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->putJson($url, $body + ['agreed' => true])->assertNotFound();
        $this->as($other, $theirs)->postJson('/api/customers', $body + ['agreed' => true])->assertCreated(); // The same person may buy in two shops.
        $tenant->users()->attach($other, ['role' => 'marketer']);
        $this->as($other, $tenant)->get('/api/customers/export')->assertForbidden();
        $this->as($other, $tenant)->postJson('/api/customers', ['email' => 'x@example.com', 'agreed' => true])->assertForbidden();
    }

    public function test_only_the_chosen_group_goes_to_mailchimp(): void
    {
        [$user, $tenant] = $this->workspace();
        $account = $this->inTenant($tenant, function () {
            foreach ([['de@example.com', 'DE', 2, 'subscribed'], ['de-no@example.com', 'DE', 2, 'no_consent'], ['de-once@example.com', 'DE', 1, 'subscribed'], ['in@example.com', 'IN', 5, 'subscribed']] as [$email, $country, $orders, $status]) {
                Contact::create(compact('email', 'country', 'orders', 'status'));
            }

            return ChannelAccount::create(['provider' => 'mailchimp', 'external_id' => 'm1', 'name' => 'Mail', 'status' => 'connected', 'credentials' => [], 'options' => ['publish' => [['id' => 'l1', 'name' => 'Germany']]]]);
        });
        $sent = [];
        $this->mock(MailchimpChannel::class)->shouldReceive('addMembers')->once()->andReturnUsing(function ($a, $list, $people) use (&$sent) {
            $sent = array_column($people, 'email');

            return ['added' => count($people), 'refused' => 0];
        });
        $body = ['account_id' => $account->id, 'audience' => 'l1', 'confirmed' => true, 'country' => 'DE', 'orders' => 'repeat'];
        $this->as($user, $tenant)->postJson('/api/customers/send', $body)->assertOk()->assertJsonPath('message', 'Sending 1 person. You get a notice when it is done.');
        $this->assertSame(['de@example.com'], $sent);
        $this->as($user, $tenant)->postJson('/api/customers/send', $body)->assertUnprocessable();
    }

    public function test_campaigns_start_and_end_on_their_days_and_show_their_target(): void
    {
        $this->travelTo('2027-03-01 20:00:00');
        [$user, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'Asia/Kolkata']); // Already 2 March there.
        $base = ['name' => 'Spring', 'channel' => 'Facebook', 'objective' => 'Visits'];
        $id = $this->as($user, $tenant)->postJson('/api/campaigns', $base + ['starts_on' => '2027-03-02', 'ends_on' => '2027-03-03', 'target_metric' => 'visits', 'target_value' => 500])->assertOk()->assertJsonPath('progress.value', null)->json('id');
        $url = "/api/campaigns/{$id}";
        $this->as($user, $tenant)->putJson($url, $base + ['starts_on' => '2027-03-05', 'ends_on' => '2027-03-03'])->assertJsonValidationErrors('ends_on');
        $this->as($user, $tenant)->putJson($url, $base + ['target_metric' => 'visits', 'target_value' => null])->assertJsonValidationErrors('target_value');
        $status = fn () => $this->as($user, $tenant)->getJson($url)->json('status');
        $this->artisan('growvia:tick');
        $this->assertSame('planning', $status()); // Dates are checked once an hour.
        $this->artisan('growvia:tick', ['--sync' => true]);
        $this->assertSame('active', $status());
        $this->inTenant($tenant, function () {
            $account = ChannelAccount::create(['provider' => 'google', 'external_id' => 'g1', 'name' => 'G', 'status' => 'connected', 'credentials' => [], 'synced_at' => now()]);
            foreach ([['google_analytics', 'spring', ['sessions' => 320]], ['google_analytics', 'Other', ['sessions' => 900]], ['meta_ads', 'Spring', ['clicks' => 700]]] as [$source, $campaign_name, $figures]) {
                CampaignMetric::create(['channel_account_id' => $account->id] + compact('source', 'campaign_name', 'figures'));
            }
        });
        $this->as($user, $tenant)->getJson($url)->assertJsonPath('progress.value', 320)->assertJsonPath('progress.source', 'google_analytics');
        $this->as($user, $tenant)->getJson('/api/campaigns')->assertJsonPath('0.progress.value', 320)->assertJsonPath('0.ends_on', '2027-03-03');

        $this->travelTo('2027-03-03 19:00:00'); // 4 March there: the last day is over.
        $this->artisan('growvia:tick', ['--sync' => true]);
        $this->assertSame('finished', $status());
        $this->assertSame(2, $this->inTenant($tenant, fn () => Alert::where('link', "/campaigns/{$id}")->count()));
        $this->as($user, $tenant)->putJson($url, $base + ['status' => 'active'])->assertJsonValidationErrors('ends_on');
        $this->as($user, $tenant)->putJson($url, $base + ['status' => 'active', 'ends_on' => null])->assertOk()->assertJsonPath('status', 'active');
    }

    public function test_a_copied_campaign_starts_clean(): void
    {
        [$user, $tenant] = $this->workspace();
        $id = $this->inTenant($tenant, function () {
            $c = Campaign::create(['name' => 'Diwali', 'channel' => 'Facebook', 'objective' => 'Sell', 'status' => 'finished', 'landing_url' => 'https://shop.example/', 'ends_on' => '2026-11-10', 'target_metric' => 'visits', 'target_value' => 50, 'utm' => ['source' => 'facebook', 'medium' => 'social', 'campaign' => 'diwali']]);
            ContentItem::create(['campaign_id' => $c->id, 'type' => 'social_caption', 'channel' => 'Facebook', 'title' => 'Lights', 'body' => 'Text', 'status' => 'published', 'published_at' => now(), 'external_url' => 'https://fb.example/1', 'meta' => ['hashtags' => ['#diwali'], 'link' => 'https://shop.example/?utm_campaign=diwali', 'image_url' => 'https://x.example/a.jpg']]);
            ContentItem::create(['campaign_id' => $c->id, 'type' => 'outreach', 'title' => 'Hello', 'status' => 'approved']);

            return $c->id;
        });
        $new = $this->as($user, $tenant)->postJson("/api/campaigns/{$id}/copy", ['name' => 'Holi', 'texts' => true])->assertCreated()->json('id');
        $this->inTenant($tenant, function () use ($new) {
            $c = Campaign::find($new);
            $this->assertSame(['planning', null, 'visits', 'holi', 'facebook'], [$c->status, $c->ends_on, $c->target_metric, $c->utm['campaign'], $c->utm['source']]);
            $item = ContentItem::where('campaign_id', $new)->sole();
            $this->assertSame(['draft', null, null, ['hashtags' => ['#diwali']]], [$item->status, $item->published_at, $item->external_url, $item->meta]);
        });
        $empty = $this->as($user, $tenant)->postJson("/api/campaigns/{$id}/copy", ['name' => 'Empty', 'texts' => false])->assertCreated()->json('id');
        $this->as($user, $tenant)->getJson("/api/campaigns/{$empty}")->assertJsonCount(0, 'content');
        [$other, $theirs] = $this->workspace('Other');
        $this->as($other, $theirs)->postJson("/api/campaigns/{$id}/copy", ['name' => 'X', 'texts' => true])->assertNotFound();
        $tenant->users()->attach($other, ['role' => 'analyst']);
        $this->as($other, $tenant)->postJson("/api/campaigns/{$id}/copy", ['name' => 'X', 'texts' => true])->assertForbidden();
    }

    public function test_an_automation_can_be_tried_without_doing_anything(): void
    {
        [$user, $tenant] = $this->workspace();
        $steps = [['type' => 'condition', 'field' => 'score', 'operator' => 'lt', 'value' => '60'], ['type' => 'action', 'action' => 'draft_listing'], ['type' => 'action', 'action' => 'ask_approval'], ['type' => 'action', 'action' => 'create_task', 'text' => 'Look at {title} from {country}', 'due_in' => 2]];
        $try = fn (array $steps, string $trigger = 'product.created') => $this->as($user, $tenant)->postJson('/api/automations/test', ['trigger' => $trigger, 'steps' => $steps])->assertOk();
        $try($steps)->assertJsonPath('with', null)->assertJsonPath('steps.0.outcome', 'stopped')->assertJsonCount(1, 'steps');
        $this->inTenant($tenant, function () {
            $store = Store::create(['name' => 'S', 'platform' => 'csv', 'status' => 'connected']);
            Product::create(['store_id' => $store->id, 'external_id' => 'p', 'title' => 'Scarf', 'score' => 20, 'stock' => 3, 'currency' => 'INR']);
        });
        $result = $try($steps)->assertJsonPath('with', 'Scarf')->assertJsonCount(4, 'steps')->json('steps');
        $this->assertSame(['done', 'done', 'done', 'done'], array_column($result, 'outcome'));
        $this->assertStringContainsString('Would write a better listing for Scarf', $result[1]['message']);
        $this->assertStringContainsString('left empty: country', $result[3]['message']);
        $try([$steps[2]])->assertJsonPath('steps.0.outcome', 'failed');
        $try([$steps[1]], 'manual')->assertJsonPath('steps.0.outcome', 'failed');
        $this->inTenant($tenant, fn () => $this->assertSame([0, 0, 0, 0, 0], [Task::count(), ContentItem::count(), Approval::count(), Workflow::count(), WorkflowRun::count()]));
        $marketer = User::factory()->create();
        $tenant->users()->attach($marketer, ['role' => 'analyst']);
        $this->as($marketer, $tenant)->postJson('/api/automations/test', ['trigger' => 'manual', 'steps' => $steps])->assertForbidden();
    }

    public function test_a_task_from_an_automation_has_a_day_and_belongs_to_the_company(): void
    {
        $this->travelTo('2027-02-01 20:00:00');
        [, $tenant] = $this->workspace();
        $tenant->update(['timezone' => 'Asia/Kolkata']);
        $this->inTenant($tenant, function () {
            Workflow::create(['name' => 'Germans', 'trigger' => 'lead.status_changed', 'status' => 'active', 'steps' => [['type' => 'condition', 'field' => 'country', 'operator' => 'eq', 'value' => 'germany'], ['type' => 'action', 'action' => 'create_task', 'text' => 'Call {company}', 'due_in' => 2]]]);
            $lead = app(Leads::class)->add(['company' => 'Gift House', 'country' => 'Germany'], 'https://directory.example/1', 'manual');
            app(Leads::class)->move($lead, 'qualified');
            $task = Task::sole();
            $this->assertSame(['Call Gift House', $lead->id, '2027-02-04'], [$task->title, $task->lead_id, $task->due_on->toDateString()]);
            $this->assertSame('Gift House', app(WorkflowEngine::class)->example('lead.status_changed')['company']);
        });
    }
}
