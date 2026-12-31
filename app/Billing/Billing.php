<?php

namespace App\Billing;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Notifications\BillingNotice;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Payments are collected by hand. Each recorded payment covers one cycle, and the subscription is always
 * derived from them, so correcting or voiding a payment corrects the subscription too. Client workspaces never
 * pay: their subscription is a copy of the agency's.
 */
class Billing
{
    public function __construct(private TenantContext $context) {}

    /** Runs a change to a workspace's payments and recalculates its subscription in one step. */
    public function change(Tenant $tenant, callable $change): Subscription
    {
        return $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant, $change) {
            $change();

            return $this->refresh($tenant);
        }));
    }

    public function refresh(Tenant $tenant): Subscription
    {
        if ($tenant->parent_id) {
            $this->refresh($tenant->root());
            $tenant->refresh();

            return $this->context->run($tenant, fn () => Subscription::with('plan')->firstOrFail());
        }

        return $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
            $now = CarbonImmutable::now();
            $today = $now->setTimezone($tenant->timezone)->toDateString();
            $startOf = fn (string $day) => CarbonImmutable::parse($day, $tenant->timezone)->startOfDay()->utc();
            $endOf = fn (string $day) => CarbonImmutable::parse($day, $tenant->timezone)->endOfDay()->startOfSecond()->utc();
            $sub = Subscription::lockForUpdate()->firstOrFail(); // One at a time, so nobody is reminded twice.
            $before = $sub->status;
            $grace = (int) config('growvia.billing.grace_days');

            $payments = Payment::whereNull('voided_at')->orderBy('id')->get();
            $started = $payments->filter(fn ($p) => $p->cycle_start->toDateString() <= $today);
            // When cycles overlap, the payment recorded last decides (for example a mid-cycle upgrade).
            $current = $started->last(fn ($p) => $p->cycle_end->toDateString() >= $today);
            $trialEnd = $sub->trial_ends_at?->toImmutable();

            if ($current) {
                $state = ['status' => 'active', 'plan_id' => $current->plan_id, 'payment_id' => $current->id, 'period_start' => $startOf($current->cycle_start->toDateString()), 'period_end' => $endOf($current->cycle_end->toDateString())];
            } elseif ($trialEnd?->gt($now)) {
                $state = ['status' => 'trialing', 'plan_id' => $sub->trial_plan_id ?? $sub->plan_id, 'payment_id' => null, 'period_start' => $sub->created_at, 'period_end' => $trialEnd];
            } else {
                $last = $started->sortBy(fn ($p) => $p->cycle_end->toDateString())->last();
                $lastEnd = $last ? $endOf($last->cycle_end->toDateString()) : null;
                $state = $last && (! $trialEnd || $lastEnd->gte($trialEnd))
                    ? ['plan_id' => $last->plan_id, 'payment_id' => $last->id, 'period_start' => $startOf($last->cycle_start->toDateString()), 'period_end' => $lastEnd]
                    : ['plan_id' => $sub->trial_plan_id ?? $sub->plan_id, 'payment_id' => null, 'period_start' => $sub->created_at, 'period_end' => $trialEnd ?? $now];
                $state['status'] = $now->lt($state['period_end']->addDays($grace)) ? 'past_due' : 'expired';
            }

            $end = $state['period_end'];
            $remindAt = $end->subDays((int) config('growvia.billing.reminder_days'));
            $future = $payments->filter(fn ($p) => $p->cycle_start->toDateString() > $today)->map(fn ($p) => $startOf($p->cycle_start->toDateString()));
            $renewed = $future->contains(fn ($start) => $start->lte($end->addDay()));
            $reminded = $sub->reminded_for?->equalTo($end) ?? false;
            $remind = in_array($state['status'], ['active', 'trialing'], true) && ! $renewed && ! $reminded && $now->gte($remindAt);
            if ($remind) {
                $state['reminded_for'] = $end;
            }
            $state['next_change_at'] = collect([$end->addSecond(), $end->addDays($grace), $reminded || $remind ? null : $remindAt, ...$future])->filter(fn ($at) => $at?->gt($now))->min();

            $sub->update($state);
            if ($tenant->plan_id !== $state['plan_id']) {
                $tenant->update(['plan_id' => $state['plan_id']]);
                $tenant->unsetRelation('plan');
            }
            $clients = $tenant->clients()->pluck('id');
            if ($clients->isNotEmpty()) {
                Tenant::whereIn('id', $clients)->update(['plan_id' => $state['plan_id']]);
                Subscription::acrossTenants()->whereIn('tenant_id', $clients)->update(self::copy($sub));
            }
            $this->announce($tenant, $sub, $before, $remind);

            return $sub->load('plan');
        }));
    }

    /** What a client workspace takes over from its agency's subscription. */
    public static function copy(Subscription $sub): array
    {
        return $sub->only(['plan_id', 'status', 'period_start', 'period_end', 'next_change_at']);
    }

    /** Recalculates only when a cycle, grace period or reminder is due. */
    public function current(Tenant $tenant): Subscription
    {
        $sub = $this->context->run($tenant, fn () => Subscription::firstOrFail());

        return $sub->next_change_at?->isPast() ? $this->refresh($tenant) : $sub;
    }

    private function announce(Tenant $tenant, Subscription $sub, string $before, bool $remind): void
    {
        $day = $sub->period_end->copy()->setTimezone($tenant->timezone)->format('j M Y');
        $changed = $sub->status !== $before;
        if ($changed) {
            Audit::log('billing.status_changed', $sub->status, ['from' => $before]);
        }
        $message = match (true) {
            $changed && $sub->status === 'past_due' => "Your plan ended on {$day}. Renew it to keep working after the grace period.",
            $changed && $sub->status === 'expired' => 'Your plan has expired and the workspace is read-only until it is renewed.',
            $remind => ($sub->status === 'trialing' ? 'Your trial ends' : 'Your current cycle ends')." on {$day}.",
            default => null,
        };
        if ($message) {
            Audit::alert($message, $sub->status === 'expired' ? 'error' : 'info', '/settings/plan');
            $owners = $tenant->users()->wherePivot('role', 'owner')->get();
            DB::afterCommit(fn () => rescue(fn () => Notification::send($owners, new BillingNotice($tenant->name, $message))));
        }
    }
}
