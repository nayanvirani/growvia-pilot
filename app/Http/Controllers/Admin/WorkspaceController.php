<?php

namespace App\Http\Controllers\Admin;

use App\Billing\Billing;
use App\Billing\PlanLimits;
use App\Billing\Receipt;
use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\CreditTopup;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SupportRequest;
use App\Models\Tenant;
use App\Notifications\PaymentReceived;
use App\Platform\Support;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class WorkspaceController extends Controller
{
    public function __construct(private TenantContext $context, private Billing $billing) {}

    public function index(Request $request)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:trialing,active,past_due,expired,suspended']);
        $status = $f['status'] ?? null;
        $page = Tenant::with('plan:id,name', 'parent:id,name')->withCount('users')
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('name', "%{$v}%")->orWhereHas('users', fn ($u) => $u->whereLike('email', "%{$v}%"))))
            ->when($status === 'suspended', fn ($q) => $q->where('status', 'suspended'))
            ->when($status && $status !== 'suspended', fn ($q) => $q->where('status', 'active')->whereIn('id', Subscription::acrossTenants()->where('status', $status)->select('tenant_id')))
            ->latest('id')->paginate(25);
        $subs = Subscription::acrossTenants()->whereIn('tenant_id', $page->pluck('id'))->get()->keyBy('tenant_id');

        return $page->through(fn ($t) => $t->only(['id', 'name', 'timezone', 'created_at', 'users_count']) + [
            'plan' => $t->plan->name, 'agency' => $t->parent?->name, 'status' => $t->status === 'suspended' ? 'suspended' : $subs[$t->id]->status, 'period_end' => $subs[$t->id]->period_end,
        ]);
    }

    public function show(Tenant $tenant)
    {
        $subscription = $this->billing->current($tenant->loadMissing('parent'));

        return $this->context->run($tenant->refresh(), fn () => [
            'workspace' => $tenant->only(['id', 'name', 'status', 'timezone', 'shop_url', 'created_at', 'onboarded_at']),
            'owners' => $tenant->users()->wherePivot('role', 'owner')->get()->map->only(['name', 'email']),
            'subscription' => $subscription->load('plan'),
            'usage' => app(PlanLimits::class)->summary(),
            'agency' => $tenant->parent?->only(['id', 'name']), 'clients' => $tenant->clients()->orderBy('name')->get(['id', 'name', 'status']),
            'requests' => SupportRequest::with('plan:id,name', 'user:id,name,email')->where('status', 'open')->oldest('id')->get(),
            'topups' => CreditTopup::with('recorder:id,name')->latest('paid_on')->latest('id')->get()->makeVisible('note'),
            'payments' => Payment::with('plan:id,name', 'recorder:id,name')->latest('cycle_start')->latest('id')->get()->makeVisible('note'),
            'plans' => Plan::orderBy('sort')->get(['id', 'name', 'price_inr', 'active']),
            'today' => now($tenant->timezone)->toDateString(),
        ]);
    }

    public function status(Request $request, Tenant $tenant)
    {
        $status = $request->validate(['status' => 'required|in:active,suspended'])['status'];
        $tenant->update(['status' => $status]);
        // An agency takes its clients with it. Ones that were suspended on their own stay suspended.
        $status === 'active' ? $tenant->clients()->where('status', 'paused')->update(['status' => 'active']) : $tenant->clients()->where('status', 'active')->update(['status' => 'paused']);
        $this->log($tenant, "workspace.{$status}");

        return $this->show($tenant);
    }

    public function trial(Request $request, Tenant $tenant)
    {
        $this->payer($tenant);
        $data = $request->validate(['ends_on' => 'required|date|before:+3 years', 'plan_id' => 'required|exists:plans,id']);
        $end = CarbonImmutable::parse($data['ends_on'], $tenant->timezone)->endOfDay()->startOfSecond()->utc();
        $this->billing->change($tenant, fn () => Subscription::firstOrFail()->update(['trial_ends_at' => $end, 'trial_plan_id' => $data['plan_id'], 'reminded_for' => null]));
        $this->log($tenant, 'billing.trial_changed', ['ends_on' => $data['ends_on']]);

        return $this->show($tenant);
    }

    /** Record a payment, or correct one that was recorded wrongly. */
    public function savePayment(Request $request, Tenant $tenant, ?int $payment = null)
    {
        $this->payer($tenant);
        $data = $request->validate([
            'plan_id' => 'required|exists:plans,id', 'method' => ['required', Rule::in(Payment::METHODS)],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999', Rule::when($request->input('method') !== 'complimentary', 'gt:0')], 'currency' => 'required|string|size:3|uppercase',
            'reference' => 'nullable|string|max:120', 'paid_on' => 'required|date|before_or_equal:+1 day', 'cycle_start' => 'required|date', 'cycle_end' => 'required|date|after_or_equal:cycle_start|before:+10 years', 'note' => 'nullable|string|max:1000',
        ], ['amount.gt' => 'Enter the amount you received. For a free cycle choose Complimentary.']);
        if ($data['method'] === 'complimentary') {
            $data['amount'] = 0;
        }
        $this->billing->change($tenant, function () use ($data, $payment, $request, $tenant) {
            if ($payment) {
                $row = Payment::findOrFail($payment);
                abort_if($row->voided_at !== null, 422, 'A voided payment cannot be changed.');
                $row->update($data);
            } else {
                $this->receipt($tenant, Payment::create($data + ['recorded_by' => $request->user('admin')->id]));
            }
        });
        $this->close($request, $tenant, 'Your payment was received and your plan is up to date.');
        $this->log($tenant, $payment ? 'billing.payment_corrected' : 'billing.payment_recorded', ['amount' => "{$data['amount']} {$data['currency']}", 'cycle' => "{$data['cycle_start']} to {$data['cycle_end']}"]);

        return $this->show($tenant);
    }

    public function voidPayment(Request $request, Tenant $tenant, int $payment)
    {
        $reason = $request->validate(['reason' => 'required|string|max:200'])['reason'];
        $this->billing->change($tenant, fn () => Payment::whereNull('voided_at')->findOrFail($payment)->update(['voided_at' => now(), 'void_reason' => $reason]));
        $this->log($tenant, 'billing.payment_voided', ['payment' => $payment, 'reason' => $reason]);

        return $this->show($tenant);
    }

    /** Extra AI credits the customer paid for by hand. */
    public function saveTopup(Request $request, Tenant $tenant)
    {
        $this->payer($tenant);
        $data = $request->validate([
            'credits' => 'required|integer|min:1|max:10000000', 'method' => ['required', Rule::in(Payment::METHODS)],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999', Rule::when($request->input('method') !== 'complimentary', 'gt:0')], 'currency' => 'required|string|size:3|uppercase',
            'reference' => 'nullable|string|max:120', 'paid_on' => 'required|date|before_or_equal:+1 day', 'note' => 'nullable|string|max:1000',
        ], ['amount.gt' => 'Enter the amount you received. For free credits choose Complimentary.']);
        $data['amount'] = $data['method'] === 'complimentary' ? 0 : $data['amount'];
        $this->context->run($tenant, function () use ($data, $request, $tenant) {
            $this->receipt($tenant, CreditTopup::create($data + ['recorded_by' => $request->user('admin')->id]));
            Audit::alert("{$data['credits']} extra AI credits were added.", 'info', '/settings/plan');
        });
        $this->close($request, $tenant, "{$data['credits']} AI credits were added.");
        $this->log($tenant, 'billing.credits_added', ['credits' => $data['credits'], 'amount' => "{$data['amount']} {$data['currency']}"]);

        return $this->show($tenant);
    }

    public function voidTopup(Request $request, Tenant $tenant, int $topup)
    {
        $reason = $request->validate(['reason' => 'required|string|max:200'])['reason'];
        $this->context->run($tenant, fn () => CreditTopup::whereNull('voided_at')->findOrFail($topup)->update(['voided_at' => now(), 'void_reason' => $reason]));
        $this->log($tenant, 'billing.credits_voided', ['topup' => $topup, 'reason' => $reason]);

        return $this->show($tenant);
    }

    public function topups(Request $request)
    {
        $page = $this->between(CreditTopup::acrossTenants(), $request)->paginate(30);
        $names = Tenant::whereIn('id', $page->pluck('tenant_id'))->pluck('name', 'id');

        return $page->through(fn ($p) => $p->toArray() + ['workspace' => $names[$p->tenant_id]]);
    }

    public function showReceipt(Tenant $tenant, string $kind, int $id)
    {
        return $this->context->run($tenant, fn () => Receipt::of($tenant, $kind, $id, voided: true));
    }

    /** Tells the owners that the money arrived. Free cycles need no receipt. */
    private function receipt(Tenant $tenant, Payment|CreditTopup $row): void
    {
        if ($row->amount > 0) {
            $owners = $tenant->users()->wherePivot('role', 'owner')->get();
            DB::afterCommit(fn () => rescue(fn () => Notification::send($owners, new PaymentReceived($tenant->name, $row))));
        }
    }

    /** Recording what a workspace asked for also answers its request. */
    private function close(Request $request, Tenant $tenant, string $answer): void
    {
        if ($id = $request->integer('request_id')) {
            app(Support::class)->answer($tenant, $id, $request->user('admin'), $answer);
        }
    }

    /** Client workspaces run on their agency's plan. */
    private function payer(Tenant $tenant): void
    {
        if ($tenant->parent_id) {
            throw new UserError('This is a client workspace. Record payments and trials on its agency.');
        }
    }

    public function payments(Request $request)
    {
        $page = $this->paymentQuery($request)->with('plan:id,name', 'recorder:id,name')->paginate(30);
        $names = Tenant::whereIn('id', $page->pluck('tenant_id'))->pluck('name', 'id');

        return $page->through(fn ($p) => $p->toArray() + ['workspace' => $names[$p->tenant_id]]);
    }

    public function exportPayments(Request $request)
    {
        $names = Tenant::pluck('name', 'id');

        return Csv::download('payments.csv', ['paid_on', 'workspace', 'plan', 'amount', 'currency', 'method', 'reference', 'cycle_start', 'cycle_end', 'voided', 'note'], $this->paymentQuery($request)->with('plan:id,name')->lazy()->map(fn ($p) => [
            $p->paid_on->toDateString(), $names[$p->tenant_id], $p->plan->name, $p->amount, $p->currency, $p->method, $p->reference, $p->cycle_start->toDateString(), $p->cycle_end->toDateString(), $p->voided_at ? 'yes' : 'no', $p->note,
        ])->concat($this->between(CreditTopup::acrossTenants(), $request)->lazy()->map(fn ($p) => [
            $p->paid_on->toDateString(), $names[$p->tenant_id], "{$p->credits} AI credits", $p->amount, $p->currency, $p->method, $p->reference, '', '', $p->voided_at ? 'yes' : 'no', $p->note,
        ])));
    }

    private function paymentQuery(Request $request)
    {
        return $this->between(Payment::acrossTenants(), $request);
    }

    private function between(Builder $query, Request $request): Builder
    {
        $f = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        return $query->when($f['from'] ?? null, fn ($q, $v) => $q->where('paid_on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('paid_on', '<=', $v))->latest('paid_on')->latest('id');
    }

    /** In the platform log and in the workspace's own activity log. */
    private function log(Tenant $tenant, string $action, array $metadata = []): void
    {
        AdminLog::record($action, $tenant->name, $metadata + ['workspace_id' => $tenant->id]);
        $this->context->run($tenant, fn () => Audit::as('Support', fn () => Audit::log($action, null, $metadata)));
    }
}
