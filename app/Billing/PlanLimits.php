<?php

namespace App\Billing;

use App\Ai\AiException;
use App\Models\AgentRun;
use App\Models\AiUsage;
use App\Models\CreditTopup;
use App\Models\Invitation;
use App\Models\Lead;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Workflow;
use App\Notifications\CreditsLow;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Counts use against the plan. An agency and its client workspaces share one plan, so they are counted together. */
class PlanLimits
{
    private const LABELS = ['stores' => 'connected stores', 'ai_credits' => 'AI credits this month', 'ai_daily' => 'AI credits today', 'leads' => 'new leads this month', 'workflows' => 'automations', 'members' => 'team members', 'workspaces' => 'client workspaces'];

    public function __construct(private TenantContext $context) {}

    public function used(string $key): int
    {
        $month = now()->startOfMonth();
        $root = $this->root();
        $family = Tenant::where('id', $root->id)->orWhere('parent_id', $root->id)->select('id');
        $in = fn (string $model) => $model::acrossTenants()->whereIn('tenant_id', $family);

        return match ($key) {
            // Products read from a public website are a preview, not a connected store.
            'stores' => $in(Store::class)->where('status', '!=', 'disconnected')->where('platform', '!=', 'web')->count(),
            'ai_credits' => (int) $in(AiUsage::class)->where('created_at', '>=', $month)->where('status', '!=', 'failed')->selectRaw('COALESCE(SUM(credits), 0) - COALESCE(SUM(topup), 0) as n')->toBase()->value('n'),
            'ai_daily' => (int) $in(AiUsage::class)->where('created_at', '>=', now()->startOfDay())->where('status', '!=', 'failed')->sum('credits'),
            'leads' => $in(Lead::class)->where('created_at', '>=', $month)->count(),
            'workflows' => $in(Workflow::class)->count(),
            // Someone who works in several client workspaces is one person.
            'members' => DB::table('tenant_user')->whereIn('tenant_id', $family)->distinct()->count('user_id') + $in(Invitation::class)->whereNull('accepted_at')->where('expires_at', '>', now())->distinct()->count('email'),
            'workspaces' => Tenant::where('parent_id', $root->id)->count(),
        };
    }

    public function limit(string $key): int
    {
        return (int) ($this->root()->loadMissing('plan')->plan->limits[$key] ?? 0);
    }

    public function left(string $key): int
    {
        $left = max(0, $this->limit($key) - $this->used($key)) + ($key === 'ai_credits' ? $this->extra() : 0);
        $own = $key === 'ai_credits' ? $this->ownLimit() : null;

        return $own === null ? $left : min($left, max(0, $own - $this->ownCredits()));
    }

    /** What the agency lets this client workspace use in a month. Null: no limit of its own. */
    private function ownLimit(): ?int
    {
        $id = $this->context->tenant()->parent_id ? $this->context->id() : null;
        $limit = $id ? Tenant::whereKey($id)->value('credit_limit') : null;

        return $limit === null ? null : (int) $limit;
    }

    private function ownCredits(): int
    {
        return (int) AiUsage::where('created_at', '>=', now()->startOfMonth())->where('status', '!=', 'failed')->sum('credits');
    }

    /** What one person used this month here, with the work of the agent they started. */
    public function personCredits(int $user): int
    {
        return (int) AiUsage::where('created_at', '>=', now()->startOfMonth())->where('status', '!=', 'failed')
            ->where(fn ($q) => $q->where('user_id', $user)->orWhereIn('agent_run_id', AgentRun::where('started_by', $user)->select('id')))->sum('credits');
    }

    /** An owner can give each person a limit. Work that nobody started, such as the weekly plan, has none. */
    private function assertPerson(int $credits, array $usage): void
    {
        $user = $usage['user_id'] ?? (isset($usage['agent_run_id']) ? AgentRun::whereKey($usage['agent_run_id'])->value('started_by') : null);
        $limit = $user ? DB::table('tenant_user')->where('tenant_id', $this->context->id())->where('user_id', $user)->value('credit_limit') : null;
        if ($limit !== null && $this->personCredits((int) $user) + $credits > $limit) {
            throw new LimitReached("You may use {$limit} AI credits a month here, and there are not enough left. An owner or admin can change this under Settings, Team.");
        }
    }

    /**
     * Tells the owner and admins once a month when a fifth of the credits is left, and once when none is.
     * Called every hour inside the workspace.
     */
    public function warn(): void
    {
        $tenant = $this->context->tenant();
        $all = $this->ownLimit() ?? ($tenant->parent_id ? 0 : $this->limit('ai_credits'));
        if ($all < 1) {
            return;
        }
        $left = $this->left('ai_credits');
        $state = match (true) {
            $left < 1 => 'none', $left <= $all * 0.2 => 'low', default => null,
        };
        $told = explode(':', (string) $tenant->credits_told) + [1 => ''];
        $month = now()->format('Y-m');
        if (! $state || ($told[0] === $month && ($told[1] === $state || $told[1] === 'none'))) {
            return;
        }
        $tenant->update(['credits_told' => "{$month}:{$state}"]); // First, so a failure is not repeated every hour.
        Audit::alert($left ? "{$left} AI credits are left this month. When they are gone, the agent waits until next month." : 'The AI credits of this month are used up. The agent waits until next month.', 'warning', $tenant->parent_id ? null : '/settings/plan');
        Notification::send($tenant->managers()->get(), (new CreditsLow($tenant->name, $left, $tenant->parent_id !== null))->brandedFor($tenant));
    }

    /** Top-up credits that are still there. */
    public function extra(): int
    {
        $root = $this->root();
        $bought = (int) CreditTopup::acrossTenants()->where('tenant_id', $root->id)->whereNull('voided_at')->sum('credits');

        return max(0, $bought - (int) Tenant::whereKey($root->id)->value('extra_used'));
    }

    /** Checks the limit and creates in one locked step, so parallel requests cannot overshoot it. */
    public function within(string $key, callable $create, int $amount = 1): mixed
    {
        return $this->locked(function () use ($key, $create, $amount) {
            $limit = $this->limit($key);
            if ($this->used($key) + $amount > $limit) {
                throw new LimitReached($limit ? "Your plan includes {$limit} ".self::LABELS[$key].' and they are used up. A bigger plan gives you more.' : 'Your plan does not include '.self::LABELS[$key].'.');
            }

            return $create();
        });
    }

    /** Takes AI credits: the monthly ones first, then the top-up. A daily cap of 0 means there is none. */
    public function spend(int $credits, array $usage): AiUsage
    {
        return $this->locked(function () use ($credits, $usage) {
            $daily = $this->limit('ai_daily');
            if ($daily && $this->used('ai_daily') + $credits > $daily) {
                throw new AiException("Your plan allows {$daily} AI credits a day. It goes on tomorrow.", $credits > $daily ? null : now()->addDay()->startOfDay());
            }
            $own = $this->ownLimit();
            if ($own !== null && $this->ownCredits() + $credits > $own) {
                throw new LimitReached("This workspace may use {$own} AI credits a month, and there are not enough left. Ask your agency for more, or go on next month.");
            }
            $this->assertPerson($credits, $usage);
            $monthly = max(0, $this->limit('ai_credits') - $this->used('ai_credits'));
            $topup = max(0, $credits - $monthly);
            if ($topup > $this->extra()) {
                throw new LimitReached($credits === 1 || $monthly + $this->extra() === 0 ? 'Your AI credits for this month are used up. A top-up or a bigger plan gives you more.' : "This needs {$credits} AI credits and you have ".($monthly + $this->extra()).' left.');
            }
            if ($topup) {
                Tenant::whereKey($this->root()->id)->increment('extra_used', $topup);
            }

            return AiUsage::create($usage + ['credits' => $credits, 'topup' => $topup]);
        });
    }

    /** Nothing was delivered, so nothing is charged. */
    public function refund(AiUsage $usage): void
    {
        $this->locked(function () use ($usage) {
            if ($usage->topup) {
                Tenant::whereKey($this->root()->id)->decrement('extra_used', $usage->topup);
            }
            $usage->update(['status' => 'failed', 'credits' => 0, 'topup' => 0]);
        });
    }

    /** @return list<array{key: string, label: string, used: int, limit: int, extra?: int}> */
    public function summary(): array
    {
        $keys = array_filter(array_keys(self::LABELS), fn ($key) => ! in_array($key, ['workspaces', 'ai_daily'], true) || $this->limit($key) > 0);

        $own = $this->ownLimit();

        return array_values(array_map(fn ($key) => $key === 'ai_credits' && $own !== null ? ['key' => $key, 'label' => ucfirst(self::LABELS[$key]), 'used' => $this->ownCredits(), 'limit' => $own, 'extra' => 0] : ['key' => $key, 'label' => ucfirst(self::LABELS[$key]), 'used' => $this->used($key), 'limit' => $this->limit($key)] + ($key === 'ai_credits' ? ['extra' => $this->extra()] : []), $keys));
    }

    private function root(): Tenant
    {
        return $this->context->tenant()->root();
    }

    private function locked(callable $work): mixed
    {
        return DB::transaction(function () use ($work) {
            Tenant::whereKey($this->root()->id)->lockForUpdate()->first(['id']);

            return $work();
        });
    }
}
