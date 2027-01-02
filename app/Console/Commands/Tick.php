<?php

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Approvals\Approvals;
use App\Billing\Billing;
use App\Billing\PlanLimits;
use App\Campaigns\Campaigns;
use App\Campaigns\SplitTests;
use App\Catalog\Stock;
use App\Growth\AdStart;
use App\Growth\Decisions;
use App\Growth\Launches;
use App\Growth\Scenarios;
use App\Growth\Targets;
use App\Jobs\ExecuteApproval;
use App\Jobs\ReadEnquiries;
use App\Jobs\ReadMailbox;
use App\Jobs\RepeatResearch;
use App\Jobs\RunAgent;
use App\Jobs\RunWorkflow;
use App\Jobs\SendAutoMails;
use App\Jobs\SendDailyBriefing;
use App\Jobs\SendLeadMails;
use App\Jobs\SendWeeklyReport;
use App\Jobs\SyncChannel;
use App\Jobs\WatchCompetitor;
use App\Leads\IndiaMart;
use App\Leads\Leads;
use App\Leads\Mailbox;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\Approval;
use App\Models\AutoMail;
use App\Models\Campaign;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Competitor;
use App\Models\ContentItem;
use App\Models\Decision;
use App\Models\Icp;
use App\Models\Launch;
use App\Models\LeadMail;
use App\Models\Order;
use App\Models\ReportUpload;
use App\Models\ResearchProject;
use App\Models\Scenario;
use App\Models\SplitTest;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Target;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Notifications\ApprovalsWaiting;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Platform\Watch;
use App\Reports\Briefing;
use App\Reports\Progress;
use App\Reports\Rates;
use App\Reports\Unusual;
use App\Stores\Stores;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Starts everything that is due. Runs every minute; with --sync, once an hour, it also updates shops and results. */
class Tick extends Command
{
    protected $signature = 'growvia:tick {--sync : Also update every connected shop and channel}';

    protected $description = 'Start due work: billing cycles, automations, planned posts, the agent and weekly reports';

    public function handle(TenantContext $context, WorkflowEngine $engine, Billing $billing, Stores $stores, Agent $agent): int
    {
        foreach (Subscription::acrossTenants()->where('next_change_at', '<=', now())->pluck('tenant_id') as $id) {
            rescue(fn () => $billing->current(Tenant::findOrFail($id)));
        }
        $usable = Tenant::where('status', 'active')->whereIn('id', Subscription::acrossTenants()->where('status', '!=', 'expired')->select('tenant_id'))->select('id');
        $in = fn (string $model) => $model::acrossTenants()->whereIn('tenant_id', clone $usable);
        // Reading shops and results goes on below even when somebody stopped everything else.
        $moving = (clone $usable)->whereNull('stopped_at')->when(config('growvia.stopped'), fn ($q) => $q->whereRaw('1 = 0'));
        $on = fn (string $model) => $model::acrossTenants()->whereIn('tenant_id', clone $moving);

        // Runs paused with their automation have no resume_at and go on when it is switched on again.
        foreach ($on(WorkflowRun::class)->where('status', 'waiting')->where('resume_at', '<=', now())->oldest('resume_at')->limit(500)->get(['id', 'tenant_id', 'resume_at']) as $run) {
            if ($this->first("run:{$run->id}:{$run->resume_at->getTimestamp()}")) {
                RunWorkflow::dispatch($run->id, $run->tenant_id);
            }
        }
        foreach ($on(Workflow::class)->with('tenant')->where('status', 'active')->whereIn('trigger', ['schedule', 'sales.dropped'])->where('next_run_at', '<=', now())->get() as $workflow) {
            rescue(fn () => $context->run($workflow->tenant, function () use ($workflow, $engine) {
                $due = $workflow->next_run_at;
                $workflow->update(['next_run_at' => WorkflowEngine::nextRun($workflow->trigger_config ?? [], $workflow->tenant->timezone)]);
                if ($workflow->trigger === 'schedule') {
                    $engine->start($workflow, [], 'schedule:'.$due->getTimestamp());
                } elseif (($drop = WorkflowEngine::drop()) && $drop['change'] >= ($workflow->trigger_config['percent'] ?? 20)) {
                    $engine->start($workflow, $drop, 'drop:'.now()->format('o-W')); // Once a week, however long it lasts.
                }
            }));
        }

        rescue(fn () => $this->agents($context, $agent, clone $moving));

        // Approved with a place and a time: publish now.
        $due = $on(ContentItem::class)->where('status', 'scheduled')->where('scheduled_at', '<=', now())->select('id');
        foreach (Approval::acrossTenants()->where('action_type', 'publish_channel')->where('status', 'approved')->whereIn('content_item_id', clone $due)->oldest('id')->limit(200)->get(['id', 'tenant_id']) as $approval) {
            if ($this->first("approval:{$approval->id}")) {
                ExecuteApproval::dispatch($approval->id, $approval->tenant_id);
            }
        }
        // Approved while everything was stopped: its turn is now.
        foreach ($on(Approval::class)->where('status', 'approved')->whereNotNull('held_at')->oldest('id')->limit(200)->get(['id', 'tenant_id']) as $approval) {
            if ($this->first("held:{$approval->id}")) {
                ExecuteApproval::dispatch($approval->id, $approval->tenant_id);
            }
        }
        // Content the owner posts by hand becomes a task when it is due.
        $manual = ContentItem::acrossTenants()->with('tenant')->whereIn('id', $due)->whereNull('due_notified_at')->whereNotIn('id', Approval::acrossTenants()->where('action_type', 'publish_channel')->whereIn('status', ['approved', 'executing'])->whereNotNull('content_item_id')->select('content_item_id'));
        foreach ($manual->limit(200)->get() as $item) {
            rescue(fn () => $context->run($item->tenant, function () use ($item) {
                $item->update(['due_notified_at' => now()]);
                Task::create(['type' => 'publish', 'title' => mb_substr("Publish now: {$item->title}", 0, 250), 'details' => $item->body, 'link' => "/studio/{$item->id}", 'due_on' => now()]);
            }));
        }

        foreach ($on(ResearchProject::class)->where('repeat_at', '<=', now())->limit(50)->get() as $project) {
            // The next date comes first, so a failure is not repeated every minute.
            ResearchProject::acrossTenants()->whereKey($project->id)->update(['repeat_at' => now()->addMonthNoOverflow()]);
            RepeatResearch::dispatch($project->id, $project->tenant_id);
        }

        foreach ($on(Competitor::class)->where('next_at', '<=', now())->limit(50)->get(['id', 'tenant_id']) as $shop) {
            if ($this->first("competitor:{$shop->id}")) {
                WatchCompetitor::dispatch($shop->id, $shop->tenant_id);
            }
        }

        if (Providers::ready(IndiaMart::PROVIDER)) {
            foreach ($in(ChannelAccount::class)->where('provider', IndiaMart::PROVIDER)->where('status', 'connected')->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<=', now()->subMinutes(IndiaMart::EVERY_MINUTES)))->get(['id', 'tenant_id']) as $account) {
                if ($this->first("enquiries:{$account->id}")) {
                    ReadEnquiries::dispatch($account->id, $account->tenant_id);
                }
            }
        }

        foreach ($on(LeadMail::class)->where(fn ($q) => $q->where('status', 'waiting')->where('send_at', '<=', now())->orWhere(fn ($w) => $w->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(15))))->distinct()->pluck('tenant_id') as $id) {
            if ($this->first("leadmails:{$id}", 55)) {
                SendLeadMails::dispatch($id, $id);
            }
        }
        if (Providers::ready(Mailbox::PROVIDER)) {
            foreach ($in(ChannelAccount::class)->where('provider', Mailbox::PROVIDER)->where('status', 'connected')->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<=', now()->subMinutes(Mailbox::EVERY_MINUTES)))->get(['id', 'tenant_id']) as $account) {
                if ($this->first("mailbox:{$account->id}")) {
                    ReadMailbox::dispatch($account->id, $account->tenant_id);
                }
            }
        }

        $this->reports(clone $moving);
        $this->monthly(clone $moving);

        if ($this->option('sync')) {
            rescue(fn () => Watch::mail());
            rescue(fn () => Rates::refresh(), report: false);
            foreach ((clone $usable)->whereNotNull('onboarded_at')->where('daily_brief', '!=', 'off')->select('*')->with('plan', 'parent.plan')->lazyById(200) as $tenant) {
                rescue(function () use ($tenant) {
                    if (Briefing::due($tenant)) {
                        $tenant->update(['briefing' => ['day' => now($tenant->timezone)->toDateString()]]); // First, so a failure is not repeated every hour.
                        SendDailyBriefing::dispatch($tenant->id);
                    }
                });
            }
            rescue(fn () => $this->reminders($context, clone $usable));
            foreach ((clone $usable)->whereIn('id', Trouble::due())->select('*')->with('plan', 'parent.plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => Trouble::mail($tenant)));
            }
            foreach (Tenant::whereIn('id', $in(AiUsage::class)->where('created_at', '>=', now()->startOfMonth())->select('tenant_id'))->orWhere(fn ($q) => $q->whereIn('id', clone $usable)->whereHas('clients'))->with('plan', 'parent.plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => app(PlanLimits::class)->warn()));
            }
            // What was checked long ago counts less each week.
            foreach ((clone $usable)->whereIn('id', Icp::acrossTenants()->select('tenant_id'))->where(fn ($q) => $q->whereNull('leads_scored_on')->orWhere('leads_scored_on', '<=', now()->subDays(7)->toDateString()))->select('*')->limit(25)->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => app(Leads::class)->rescoreAll()));
            }
            foreach (Tenant::whereIn('id', $on(SplitTest::class)->where('status', 'running')->select('tenant_id'))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => app(SplitTests::class)->watch()));
            }
            $dated = $in(Campaign::class)->whereIn('status', ['planning', 'active'])->where(fn ($q) => $q->whereNotNull('starts_on')->orWhereNotNull('ends_on'))->select('tenant_id');
            foreach (Tenant::whereIn('id', $dated)->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => app(Campaigns::class)->due()));
            }
            foreach ((clone $usable)->whereNotNull('progress')->select('*')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => (new Progress($tenant))->monthly()));
            }
            foreach (Tenant::whereIn('id', $in(Decision::class)->where('status', 'waiting')->whereNull('note')->where('check_on', '<=', now()->toDateString())->select('tenant_id'))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => Decisions::check()));
            }
            foreach (Tenant::whereIn('id', $in(Scenario::class)->where('status', 'started')->whereNull('note')->where('check_on', '<=', now()->toDateString())->select('tenant_id'))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => Scenarios::check($tenant)));
            }
            foreach ($on(Launch::class)->where('status', 'running')->where('start_on', '<=', now()->subDays(14)->toDateString())->distinct()->pluck('tenant_id') as $id) {
                ($t = Tenant::find($id)) && rescue(fn () => $context->run($t, fn () => Launches::check()));
            }
            foreach (Tenant::whereIn('id', $in(Target::class)->whereNotNull('started_at')->where('month', '>=', now()->startOfMonth()->subMonth()->toDateString())->select('tenant_id'))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => Targets::check($tenant)));
            }
            foreach ($on(AutoMail::class)->where('active', true)->distinct()->pluck('tenant_id') as $id) {
                SendAutoMails::dispatch($id);
            }
            foreach (Tenant::whereIn('id', $on(Approval::class)->where('action_type', 'start_ad')->where('status', 'executed')->where('created_at', '>=', now()->subDays(AdStart::DAYS + 30))->select('tenant_id'))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, fn () => app(AdStart::class)->watchStock()));
            }
            if ($days = (int) config('growvia.approval_days')) {
                foreach (Tenant::whereIn('id', $in(Approval::class)->open()->where('created_at', '<', now()->subDays($days))->select('tenant_id'))->with('plan')->get() as $tenant) {
                    rescue(fn () => $context->run($tenant, fn () => app(Approvals::class)->expire()));
                }
            }
            $selling = $in(Order::class)->where('placed_at', '>=', now()->subDays(28))->select('tenant_id');
            $spending = $in(CampaignMetric::class)->where('source', 'like', '%_ads')->select('tenant_id');
            $sending = $in(ReportUpload::class)->where('created_at', '>=', now()->subDays(120))->select('tenant_id');
            foreach (Tenant::where(fn ($q) => $q->whereIn('id', $selling)->orWhereIn('id', $spending)->orWhereIn('id', $sending))->with('plan')->get() as $tenant) {
                rescue(fn () => $context->run($tenant, function () use ($tenant) {
                    Stock::warn();
                    Unusual::daily($tenant);
                }));
            }
            foreach ($in(ChannelAccount::class)->where('status', 'connected')->whereNotIn('provider', Providers::OWN_KEY)->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', now()->subHours(6)))->get(['id', 'tenant_id']) as $account) {
                SyncChannel::dispatch($account->id, $account->tenant_id);
            }
            foreach ($in(Store::class)->with(['tenant', 'integration' => fn ($q) => $q->withoutGlobalScope('tenant')])->where('status', 'connected')->where('mode', 'live')->get() as $store) {
                $i = $store->integration;
                if ($i?->failing_since?->lt(now()->subDay()) && $i->checked_at?->gt(now()->subHours(6))) {
                    continue; // Broken for more than a day: asking every hour does not help.
                }
                rescue(fn () => $context->run($store->tenant, fn () => $stores->sync($store)));
            }
        }

        return self::SUCCESS;
    }

    private function agents(TenantContext $context, Agent $agent, $usable): void
    {
        if (! config('growvia.agent.enabled')) {
            return;
        }
        foreach (Tenant::whereIn('id', $usable)->where('agent_next_at', '<=', now())->with('plan')->get() as $tenant) {
            rescue(function () use ($tenant, $context, $agent) {
                $tenant->update(['agent_next_at' => Agent::nextAt($tenant)]);
                try {
                    $context->run($tenant, fn () => $agent->weekly());
                } catch (UserError) {
                    // It is still busy with something else. The next date is already set.
                }
            });
        }
        // Start waiting runs when a place is free, and pick up runs whose worker was stopped half way.
        $stuck = AgentRun::acrossTenants()->whereIn('tenant_id', clone $usable)->where('status', 'running')->where('updated_at', '<', now()->subMinutes(10))->get(['id', 'tenant_id', 'state'])->reject(fn ($r) => ! empty($r->state['resume_at']) && CarbonImmutable::parse($r->state['resume_at'])->addMinutes(5)->isFuture());
        $free = max(0, (int) config('growvia.agent.max_parallel') - AgentRun::acrossTenants()->where('status', 'running')->count());
        $queued = $free ? AgentRun::acrossTenants()->whereIn('tenant_id', clone $usable)->where('status', 'queued')->where('updated_at', '<', now()->subMinute())->oldest('id')->limit($free)->get(['id', 'tenant_id']) : collect();
        foreach ($stuck->concat($queued) as $run) {
            RunAgent::dispatch($run->id, $run->tenant_id);
        }
    }

    /** Once for what has waited a day, in the daytime and at most every three days, so it stays a help. */
    private function reminders(TenantContext $context, $usable): void
    {
        $old = now()->subDay();
        $waiting = Approval::acrossTenants()->open()->where('created_at', '<=', $old)->groupBy('tenant_id')->selectRaw('tenant_id, MAX(created_at) as newest')->toBase()->pluck('newest', 'tenant_id');
        foreach (Tenant::whereIn('id', $usable)->whereIn('id', $waiting->keys())->where('approval_reminder', true)->with('parent.plan')->get() as $tenant) {
            rescue(function () use ($tenant, $waiting, $context) {
                $last = $tenant->approvals_reminded_at;
                $known = $last && ($last->gt(now()->subDays(3)) || $last->copy()->subDay()->gte($waiting[$tenant->id]));
                $hour = now($tenant->timezone)->hour;
                if ($known || $hour < 9 || $hour >= 18) {
                    return;
                }
                $tenant->update(['approvals_reminded_at' => now()]); // First, so a failure is not repeated every hour.
                $context->run($tenant, function () use ($tenant) {
                    $open = Approval::open();
                    Notification::send($tenant->reviewers()->get(), (new ApprovalsWaiting($tenant->name, (clone $open)->count(), $open->oldest('id')->limit(5)->pluck('title')->all()))->brandedFor($tenant));
                });
            });
        }
    }

    private function reports($usable): void
    {
        foreach (Tenant::whereIn('id', $usable)->where('weekly_report', true)->whereNotNull('onboarded_at')->where(fn ($q) => $q->whereNull('last_report_on')->orWhere('last_report_on', '<=', now()->subDays(6)))->with('plan')->get() as $tenant) {
            rescue(function () use ($tenant) {
                $monday = CarbonImmutable::now($tenant->timezone)->startOfWeek(CarbonImmutable::MONDAY);
                if (now()->lt($monday->setTime(8, 0)) || $tenant->last_report_on?->toDateString() === $monday->toDateString() || $tenant->onboarded_at->gt($monday)) {
                    return;
                }
                $tenant->update(['last_report_on' => $monday->toDateString()]); // First, so a failure is not repeated every minute.
                SendWeeklyReport::dispatch($tenant->id);
            });
        }
    }

    /** In the first week of a month, for the month that is over. */
    private function monthly($usable): void
    {
        foreach (Tenant::whereIn('id', $usable)->where('monthly_report', true)->whereNotNull('onboarded_at')->where(fn ($q) => $q->whereNull('last_month_on')->orWhere('last_month_on', '<=', now()->subDays(26)))->get() as $tenant) {
            rescue(function () use ($tenant) {
                $now = CarbonImmutable::now($tenant->timezone);
                $first = $now->startOfMonth();
                if ($now->day > 7 || $now->lt($first->setTime(8, 0)) || $tenant->last_month_on?->toDateString() === $first->toDateString() || $tenant->onboarded_at->gt($first)) {
                    return;
                }
                $tenant->update(['last_month_on' => $first->toDateString()]); // First, so a failure is not repeated every minute.
                SendWeeklyReport::dispatch($tenant->id, true);
            });
        }
    }

    /** This command runs every minute. Work that still waits in line is not queued again at once. */
    private function first(string $what, int $seconds = 300): bool
    {
        return Cache::add("tick:{$what}", 1, $seconds);
    }
}
