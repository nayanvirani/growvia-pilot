<?php

namespace App\Billing;

use App\Models\AiUsage;
use App\Models\Invitation;
use App\Models\Lead;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class PlanLimits
{
    private const LABELS = ['stores' => 'connected stores', 'ai_credits' => 'AI credits this month', 'leads' => 'new leads this month', 'workflows' => 'automations', 'members' => 'team members'];

    public function __construct(private TenantContext $context) {}

    public function used(string $key): int
    {
        $month = now()->startOfMonth();

        return match ($key) {
            // Products read from a public website are a preview, not a connected store.
            'stores' => Store::where('status', '!=', 'disconnected')->where('platform', '!=', 'web')->count(),
            'ai_credits' => (int) AiUsage::where('created_at', '>=', $month)->where('status', '!=', 'failed')->sum('credits'),
            'leads' => Lead::where('created_at', '>=', $month)->count(),
            'workflows' => Workflow::count(),
            'members' => $this->context->tenant()->users()->count() + Invitation::whereNull('accepted_at')->where('expires_at', '>', now())->count(),
        };
    }

    public function limit(string $key): int
    {
        return (int) ($this->context->tenant()->plan->limits[$key] ?? 0);
    }

    public function left(string $key): int
    {
        return max(0, $this->limit($key) - $this->used($key));
    }

    /** Checks the limit and creates in one locked step, so parallel requests cannot overshoot it. */
    public function within(string $key, callable $create, int $amount = 1): mixed
    {
        return DB::transaction(function () use ($key, $create, $amount) {
            Tenant::whereKey($this->context->id())->lockForUpdate()->first(['id']);
            $limit = $this->limit($key);
            if ($this->used($key) + $amount > $limit) {
                throw new LimitReached("Your plan includes {$limit} ".self::LABELS[$key].' and they are used up. A bigger plan gives you more.');
            }

            return $create();
        });
    }

    /** @return list<array{key: string, label: string, used: int, limit: int}> */
    public function summary(): array
    {
        return array_map(fn ($key) => ['key' => $key, 'label' => ucfirst(self::LABELS[$key]), 'used' => $this->used($key), 'limit' => $this->limit($key)], array_keys(self::LABELS));
    }
}
