<?php

namespace App\Platform;

use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\ContentItem;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Workflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Customers who stopped using the app. Only what a person did counts, and work for a client counts for its agency. */
class Quiet
{
    /** @param list<string> $plans subscription states to look at */
    public static function find(int $days, array $plans = ['trialing', 'active', 'past_due']): Builder
    {
        $since = now()->subDays($days);

        return Tenant::where('status', 'active')->whereNull('parent_id')->where('created_at', '<', $since)
            ->whereIn('id', Subscription::acrossTenants()->whereIn('status', $plans)->select('tenant_id'))
            ->whereNotIn('id', self::people()->where('audit_logs.created_at', '>=', $since)->selectRaw('COALESCE(tenants.parent_id, tenants.id)'));
    }

    /** What the Overview shows: a trial after a week, a paying customer after two. */
    public static function overview(): Collection
    {
        return collect(['trialing' => 7, 'active' => 14, 'past_due' => 14])->flatMap(fn ($days, $status) => self::find($days, [$status])->orderBy('id')->limit(5)->get(['id', 'name'])->map(fn ($t) => $t->only(['id', 'name']) + ['status' => $status]))->take(5)
            ->pipe(function ($list) {
                $last = self::last($list->pluck('id'));

                return $list->map(fn ($t) => $t + ['last_used' => $last[$t['id']] ?? null])->values();
            });
    }

    /** The last time a person did something, by workspace. */
    public static function last(Collection $ids): Collection
    {
        $latest = fn (string $column) => self::people()->whereIn("tenants.{$column}", $ids)->groupBy("tenants.{$column}")->selectRaw("tenants.{$column} as id, MAX(audit_logs.created_at) as at")->toBase()->pluck('at', 'id');
        $clients = $latest('parent_id');

        return $latest('id')->union($clients)->map(fn ($at, $id) => CarbonImmutable::parse(max($at, $clients[$id] ?? $at), 'UTC')->toISOString());
    }

    /** How far a workspace came. It shows where a customer got stuck. */
    public static function steps(): array
    {
        return [
            'store' => Store::where('status', 'connected')->where('platform', '!=', 'web')->exists(),
            'agent' => AgentRun::exists(),
            'text' => ContentItem::exists(),
            'published' => ContentItem::where('status', 'published')->exists(),
            'automation' => Workflow::where('status', 'active')->exists(),
        ];
    }

    private static function people(): Builder
    {
        return AuditLog::acrossTenants()->whereNotNull('actor_id')->join('tenants', 'tenants.id', '=', 'audit_logs.tenant_id');
    }
}
