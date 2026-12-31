<?php

namespace Tests\Feature;

use App\Ai\AiException;
use App\Jobs\ExecuteApproval;
use App\Jobs\SendWeeklyReport;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Report;
use App\Models\Task;
use App\Models\Workflow;
use App\Notifications\WeeklyReport;
use App\Reports\Metrics;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SchedulerTest extends TestCase
{
    use RefreshDatabase;

    public function test_faulty_data_of_one_workspace_does_not_stop_the_others(): void
    {
        [, $bad] = $this->workspace('Bad');
        [, $good] = $this->workspace('Good');
        $this->inTenant($bad, function () {
            $flow = Workflow::create(['name' => 'Broken', 'status' => 'active', 'trigger' => 'schedule', 'trigger_config' => ['every' => 'day', 'time' => '09:00'], 'steps' => []]);
            DB::table('workflows')->where('id', $flow->id)->update(['next_run_at' => now()->subMinute()]);
        });
        DB::table('tenants')->where('id', $bad->id)->update(['timezone' => 'Nowhere/Wrong', 'agent_next_at' => now()->subMinute(), 'weekly_report' => true, 'onboarded_at' => now()->subMonth()]);
        $this->inTenant($good, fn () => ContentItem::create(['type' => 'social_caption', 'title' => 'Hello', 'body' => 'Text', 'status' => 'scheduled', 'scheduled_at' => now()->subMinute(), 'prompt_version' => 'v']));

        $this->artisan('growvia:tick')->assertSuccessful();
        $this->artisan('growvia:tick --sync')->assertSuccessful();
        $this->inTenant($good, fn () => $this->assertSame(1, Task::where('type', 'publish')->count()));
    }

    public function test_waiting_posts_and_weekly_reports_are_queued_once(): void
    {
        [, $tenant] = $this->workspace();
        $this->travelTo(CarbonImmutable::parse('next monday 12:00', 'Asia/Kolkata'));
        $tenant->forceFill(['weekly_report' => true, 'onboarded_at' => now()->subMonth(), 'last_report_on' => null])->save();
        $this->inTenant($tenant, function () {
            $item = ContentItem::create(['type' => 'social_caption', 'title' => 'Hello', 'body' => 'Text', 'status' => 'scheduled', 'scheduled_at' => now()->subMinute(), 'prompt_version' => 'v']);
            Approval::create(['action_type' => 'publish_channel', 'title' => 'Hello', 'status' => 'approved', 'content_item_id' => $item->id, 'payload' => []]);
        });
        Queue::fake();
        $this->artisan('growvia:tick');
        $this->travel(1)->minutes();
        $this->artisan('growvia:tick');
        Queue::assertPushed(ExecuteApproval::class, 1);
        Queue::assertPushedOn('slow', SendWeeklyReport::class);
        Queue::assertPushed(SendWeeklyReport::class, 1);
        $this->travel(10)->minutes();
        $this->artisan('growvia:tick');
        Queue::assertPushed(ExecuteApproval::class, 2); // It was lost, so it is queued again.
    }

    public function test_a_weekly_report_waits_for_a_resting_ai_provider(): void
    {
        [$user, $tenant] = $this->workspace();
        Notification::fake();
        $this->mock(Metrics::class)->shouldReceive('weekly')->andThrow(new AiException('Resting', now()->addHour()));
        $job = (new SendWeeklyReport($tenant->id))->withFakeQueueInteractions();
        $job->handle(app(TenantContext::class));
        $job->assertReleased();
        Notification::assertNotSentTo($user, WeeklyReport::class);
        $this->inTenant($tenant, fn () => $this->assertSame(0, Report::count()));
    }

    public function test_a_customer_without_credits_still_gets_the_weekly_figures(): void
    {
        [$user, $tenant] = $this->workspace();
        Notification::fake();
        $tenant->plan->update(['limits' => ['ai_credits' => 0] + $tenant->plan->limits]);
        (new SendWeeklyReport($tenant->id))->handle(app(TenantContext::class));
        Notification::assertSentTo($user, WeeklyReport::class);
        $this->inTenant($tenant, fn () => $this->assertNotEmpty(Report::sole()->summary['headline']));
    }
}
