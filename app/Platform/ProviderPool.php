<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\ServiceProvider;
use App\Notifications\PlatformNotice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The ordered list of AI or e-mail providers. Decides who may be used now, counts use against the
 * limits a super admin set, and puts a provider to rest when it is used up or failing.
 */
class ProviderPool
{
    public function __construct(private string $kind) {}

    /** @return Collection<int, ServiceProvider> Every provider that could take the next request, in order. */
    public function available(): Collection
    {
        $all = ServiceProvider::where('kind', $this->kind)->where('enabled', true)->orderBy('position')->orderBy('id')->get();
        $usage = $this->usage($all->modelKeys());

        return $all->filter(function (ServiceProvider $p) use ($usage) {
            if ($p->resting()) {
                return false;
            }
            if ($p->resting_until) {
                $p->update(['resting_until' => null, 'rest_reason' => null]);
                $this->log("{$p->name} is back in use");
            }
            $used = $usage[$p->id];
            $limit = match (true) {
                $p->daily_limit !== null && $used['today'] >= $p->daily_limit => ['daily limit reached', $this->tomorrow()],
                $p->monthly_limit !== null && $used['month'] >= $p->monthly_limit => ['monthly limit reached', $this->nextMonth()],
                $p->monthly_budget !== null && $p->monthly_budget > 0 && $used['cost'] >= $p->monthly_budget => ['spending limit reached', $this->nextMonth()],
                default => null,
            };
            if ($limit) {
                $this->rest($p, ...$limit);

                return false;
            }

            return $p->minute_limit === null || ! RateLimiter::tooManyAttempts("provider:{$p->id}", $p->minute_limit);
        })->values();
    }

    public function configured(): bool
    {
        return ServiceProvider::where('kind', $this->kind)->where('enabled', true)->exists();
    }

    /** Counted before the call, so parallel requests cannot overshoot a limit. */
    public function count(ServiceProvider $p): void
    {
        RateLimiter::hit("provider:{$p->id}");
        DB::table('provider_usage')->upsert([['service_provider_id' => $p->id, 'day' => now()->toDateString(), 'requests' => 1, 'cost' => 0]], ['service_provider_id', 'day'], ['requests' => DB::raw('provider_usage.requests + 1')]);
    }

    public function succeeded(ServiceProvider $p, float $cost = 0): void
    {
        if ($cost > 0) {
            DB::table('provider_usage')->where('service_provider_id', $p->id)->where('day', now()->toDateString())->increment('cost', $cost);
        }
        $p->update(['last_used_at' => now(), 'last_error' => null]);
    }

    /** Takes a provider out of use for a while and notes why. */
    public function rest(ServiceProvider $p, string $reason, CarbonInterface $until, ?string $error = null): void
    {
        $p->update(['resting_until' => $until, 'rest_reason' => $reason, 'last_error' => $error ? mb_substr($error, 0, 1000) : $p->last_error]);
        $this->log("{$p->name} rests: {$reason}");
    }

    /** The key or login was refused. Nothing helps until a person fixes it, so the super admins are told. */
    public function rejected(ServiceProvider $p, string $error): void
    {
        $this->rest($p, 'key or login rejected', now()->addDay(), $error);
        if ($this->kind !== 'mail') {
            rescue(fn () => Notification::send(Admin::where('active', true)->get(), new PlatformNotice("{$p->name} rejected its key", "{$p->name} no longer accepts the saved key, so the next provider in your list has taken over. Enter a new key to use it again.", "/admin/providers/{$this->kind}")));
        }
    }

    public function log(string $message): void
    {
        DB::table('provider_events')->insert(['kind' => $this->kind, 'message' => mb_substr($message, 0, 250), 'created_at' => now()]);
    }

    /** When the first resting provider is expected back. */
    public function nextFree(): CarbonInterface
    {
        $at = ServiceProvider::where('kind', $this->kind)->where('enabled', true)->where('resting_until', '>', now())->min('resting_until');

        return $at ? CarbonImmutable::parse($at) : CarbonImmutable::now()->addMinute();
    }

    /** @return array<int, array{today: int, month: int, cost: float}> */
    public function usage(array $ids): array
    {
        $rows = DB::table('provider_usage')->whereIn('service_provider_id', $ids)->where('day', '>=', now()->startOfMonth()->toDateString())->groupBy('service_provider_id')
            ->selectRaw('service_provider_id as id, SUM(requests) as month, SUM(cost) as cost, SUM(CASE WHEN day = ? THEN requests ELSE 0 END) as today', [now()->toDateString()])->get()->keyBy('id');

        return array_combine($ids, array_map(fn ($id) => ['today' => (int) ($rows[$id]->today ?? 0), 'month' => (int) ($rows[$id]->month ?? 0), 'cost' => round((float) ($rows[$id]->cost ?? 0), 4)], $ids));
    }

    public function tomorrow(): CarbonInterface
    {
        return CarbonImmutable::tomorrow();
    }

    private function nextMonth(): CarbonInterface
    {
        return CarbonImmutable::now()->startOfMonth()->addMonth();
    }
}
