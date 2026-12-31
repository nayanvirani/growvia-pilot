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
            'use' => $this->use($since),
        ];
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
                'store' => $count(Store::acrossTenants()->where('status', 'connected')->whereNotIn('platform', ['csv', 'web'])),
                'agent' => $count(AgentRun::acrossTenants()),
                'published' => $count(ContentItem::acrossTenants()->where('status', 'published')),
                'leads' => $count(Lead::acrossTenants()),
                'automations' => $count(Workflow::acrossTenants()->where('status', 'active')),
            ],
        ];
    }
}
