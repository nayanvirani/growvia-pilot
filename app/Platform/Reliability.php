<?php

namespace App\Platform;

use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Store;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use Illuminate\Support\Facades\DB;

/** How well the platform worked and how it was used, counted from its own records. */
class Reliability
{
    public function figures(int $days = 7): array
    {
        $since = now()->subDays($days);
        $rate = function (string $model, string $good, string $bad, string $column = 'finished_at') use ($since) {
            $n = $model::acrossTenants()->where($column, '>=', $since)->whereIn('status', [$good, $bad])->groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status');

            return ['good' => (int) ($n[$good] ?? 0), 'bad' => (int) ($n[$bad] ?? 0)];
        };
        $late = WebhookEvent::acrossTenants()->where('status', 'processed')->where('created_at', '>=', $since)->latest('id')->limit(2000)->toBase()->get(['created_at', 'updated_at'])
            ->map(fn ($e) => max(0, strtotime($e->updated_at) - strtotime($e->created_at)));

        return [
            'days' => $days,
            'work' => [
                'sync' => $rate(SyncRun::class, 'succeeded', 'failed'),
                'automations' => $rate(WorkflowRun::class, 'succeeded', 'failed'),
                'agent' => $rate(AgentRun::class, 'done', 'failed'),
                'publishing' => $rate(Approval::class, 'executed', 'failed', 'updated_at'),
            ],
            'webhooks' => ['handled' => $late->count(), 'delay' => $late->isEmpty() ? null : (int) round($late->median()), 'waiting' => WebhookEvent::acrossTenants()->where('status', '!=', 'processed')->where('created_at', '<', now()->subMinutes(10))->count()],
            'errors' => SyncRun::acrossTenants()->join('stores', 'stores.id', '=', 'sync_runs.store_id')->where('sync_runs.status', 'failed')->where('sync_runs.finished_at', '>=', $since)
                ->groupBy('stores.platform', 'sync_runs.error_type')->selectRaw('stores.platform, sync_runs.error_type, COUNT(*) as n')->orderByDesc('n')->limit(10)->toBase()->get(),
            'switches' => DB::table('provider_events')->where('created_at', '>=', $since)->count(),
            'use' => $this->use($since), 'start' => $this->start(), 'decisions' => $this->decisions($since),
        ];
    }

    /** How fast new workspaces of the last 90 days got going. Client workspaces of agencies are left out. */
    private function start(): array
    {
        $new = Tenant::whereNull('parent_id')->where('created_at', '>=', now()->subDays(90))->toBase()->pluck('created_at', 'id');
        $first = fn (string $model, string $column, callable $only) => $only($model::acrossTenants()->whereIn('tenant_id', $new->keys())->whereNotNull($column))->groupBy('tenant_id')->selectRaw("tenant_id, MIN({$column}) as first")->toBase()->pluck('first', 'tenant_id');
        $hours = function ($firsts) use ($new) {
            $waits = $firsts->map(fn ($at, $id) => max(0, strtotime($at) - strtotime($new[$id])) / 3600);

            return ['reached' => $waits->count(), 'hours' => $waits->isEmpty() ? null : round($waits->median(), 1)];
        };

        return [
            'new' => $new->count(),
            'shop' => $hours($first(Store::class, 'created_at', fn ($q) => $q->whereIn('mode', ['live', 'file']))),
            'text' => $hours($first(Approval::class, 'reviewed_at', fn ($q) => $q->whereNotNull('reviewed_by')->whereIn('status', ['approved', 'executed', 'waiting', 'executing', 'failed']))),
        ];
    }

    /** What people decided about work of the agent and of each other, and how long it waited. */
    private function decisions($since): array
    {
        $rows = Approval::acrossTenants()->where('reviewed_at', '>=', $since)->latest('id')->limit(5000)->toBase()->get(['status', 'created_at', 'reviewed_at', 'reviewed_by']);
        $people = $rows->whereNotNull('reviewed_by');
        $waits = $people->map(fn ($a) => max(0, strtotime($a->reviewed_at) - strtotime($a->created_at)) / 3600);
        $no = $people->where('status', 'rejected')->count();

        return ['yes' => $people->whereNotIn('status', ['rejected', 'overdue', 'cancelled'])->count(), 'no' => $no, 'overdue' => $rows->where('status', 'overdue')->count(), 'hours' => $waits->isEmpty() ? null : round($waits->median(), 1)];
    }

    private function use($since): array
    {
        $live = Tenant::where('status', 'active')->select('id');
        $count = fn ($query) => $query->whereIn('tenant_id', clone $live)->distinct()->count('tenant_id');

        return [
            'workspaces' => Tenant::where('status', 'active')->count(),
            // Someone did something, which leaves out what ran by itself.
            'active' => $count(AuditLog::acrossTenants()->whereNotNull('actor_id')->where('created_at', '>=', $since)),
            'features' => [
                'store' => $count(Store::acrossTenants()->where('status', 'connected')->where('mode', 'live')),
                'agent' => $count(AgentRun::acrossTenants()),
                'published' => $count(ContentItem::acrossTenants()->where('status', 'published')),
                'leads' => $count(Lead::acrossTenants()),
                'automations' => $count(Workflow::acrossTenants()->where('status', 'active')),
            ],
        ];
    }
}
