<?php

namespace App\Guard;

use App\Channels\Channels;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Platform\Settings;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** The emergency button, for one workspace or for the whole platform. Reading orders and stock always goes on. */
class Stop
{
    public function __construct(private TenantContext $context) {}

    public function stop(string $by): void
    {
        if (Tenant::whereKey($this->context->id())->whereNull('stopped_at')->update(['stopped_at' => now(), 'stopped_by' => mb_substr($by, 0, 120)])) {
            Audit::log('everything.stopped');
            Audit::alert("{$by} stopped everything. Nothing goes out until an owner starts it again.", 'error', '/agent/stopped');
        }
    }

    public function start(): void
    {
        $missed = DB::transaction(function () {
            $missed = $this->missed();
            Tenant::whereKey($this->context->id())->update(['stopped_at' => null, 'stopped_by' => null]);

            return $missed;
        });
        $this->context->tenant()->refresh();
        Audit::log('everything.started');
        $this->tell($missed);
    }

    public function stopAll(): void
    {
        Settings::save('emergency', ['growvia.stopped' => true]);
    }

    public function startAll(): void
    {
        $waiting = Approval::acrossTenants()->where('status', 'approved')->where('action_type', 'publish_channel')->select('tenant_id');
        foreach (Tenant::whereIn('id', $waiting)->whereNull('stopped_at')->get() as $tenant) {
            rescue(fn () => $this->context->run($tenant, fn () => $this->tell($this->missed())));
        }
        Settings::save('emergency', ['growvia.stopped' => false]);
    }

    /** What stands still, and what goes on. */
    public function overview(): array
    {
        $tenant = Tenant::findOrFail($this->context->id());
        $planned = Approval::whereIn('status', ['approved', 'waiting'])->whereIn('action_type', ['publish_channel', 'publish_product', 'change_price', 'change_ad', 'start_ad', 'update_crm', 'answer_social'])->orderBy('id')->limit(100)->get();

        return [
            'stopped_at' => $tenant->stopped_at, 'stopped_by' => $tenant->stopped_by, 'by_provider' => (bool) config('growvia.stopped'),
            'agents' => AgentRun::whereIn('status', ['queued', 'running'])->get(['id', 'title']), 'automations' => Workflow::where('status', 'active')->count(),
            'planned' => $planned->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'email' => in_array($a->needs, Channels::EMAIL, true), 'at' => $a->payload['publish_at'] ?? null])->sortBy('at')->values(),
        ];
    }

    /** Planned times that passed during the stop. They are not sent late: a person chooses a new time. */
    private function missed(): int
    {
        $count = 0;
        foreach (Approval::where('status', 'approved')->where('action_type', 'publish_channel')->get() as $approval) {
            if (empty($approval->payload['publish_at']) || now()->lt($approval->payload['publish_at'])) {
                continue;
            }
            $approval->update(['status' => 'failed', 'held_at' => null, 'error' => 'Everything was stopped when this should have gone out. Choose a new time, then it goes out.', 'payload' => ['missed' => true] + $approval->payload]);
            ContentItem::whereKey($approval->content_item_id)->update(['status' => 'approved']);
            $count++;
        }

        return $count;
    }

    private function tell(int $missed): void
    {
        if ($missed) {
            Audit::alert(($missed === 1 ? '1 planned post or e-mail needs' : "{$missed} planned posts and e-mails need").' a new time, because everything was stopped when it was due.', 'error', '/approvals?show=history');
        }
    }
}
