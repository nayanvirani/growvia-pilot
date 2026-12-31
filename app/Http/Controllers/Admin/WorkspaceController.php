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
use App\Models\WorkspaceNote;
use App\Notifications\PaymentReceived;
use App\Platform\Quiet;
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
use Illuminate\Validation\ValidationException;

class WorkspaceController extends Controller
{
    public function __construct(private TenantContext $context, private Billing $billing) {}

    public function index(Request $request)
    {
        $page = $this->filtered($request)->with('plan:id,name', 'parent:id,name')->withCount('users')->paginate(25);
        $subs = Subscription::acrossTenants()->whereIn('tenant_id', $page->pluck('id'))->get()->keyBy('tenant_id');
        $last = Quiet::last($page->pluck('id'));

        return $page->through(fn ($t) => $t->only(['id', 'name', 'timezone', 'created_at', 'users_count']) + [
            'plan' => $t->plan->name, 'agency' => $t->parent?->name, 'status' => $t->status === 'suspended' ? 'suspended' : $subs[$t->id]->status, 'period_end' => $subs[$t->id]->period_end, 'last_used' => $last[$t->id] ?? null,
        ]);
    }

    public function export(Request $request)
    {
        $subs = Subscription::acrossTenants()->get(['tenant_id', 'status', 'period_end'])->keyBy('tenant_id');
        $rows = $this->filtered($request)->with(['plan:id,name', 'parent:id,name', 'users' => fn ($q) => $q->wherePivot('role', 'owner')])->get();
        AdminLog::record('workspaces.exported', null, ['workspaces' => $rows->count()]);

        return Csv::download('workspaces.csv', ['workspace', 'owner', 'email', 'plan', 'status', 'cycle_ends', 'client_of', 'since'], $rows->map(fn ($t) => [
            $t->name, $t->users->pluck('name')->implode('; '), $t->users->pluck('email')->implode('; '), $t->plan->name, $t->status === 'active' ? $subs[$t->id]->status : $t->status,
            $subs[$t->id]->period_end->setTimezone($t->timezone)->toDateString(), $t->parent?->name, $t->created_at->toDateString(),
        ]));
    }

    private function filtered(Request $request): Builder
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:trialing,active,past_due,expired,suspended', 'plan' => 'nullable|integer', 'ending' => 'nullable|in:7,14,30', 'quiet' => 'nullable|in:7,14,30']);
        $status = $f['status'] ?? null;
        $end = Subscription::acrossTenants()->whereColumn('tenant_id', 'tenants.id')->select('period_end');

        return Tenant::query()->when($f['plan'] ?? null, fn ($q, $v) => $q->where('plan_id', $v))
            ->when($f['quiet'] ?? null, fn ($q, $v) => $q->whereIn('id', Quiet::find((int) $v)->select('id')))
            // Clients of an agency have no cycle of their own to renew.
            ->when($f['ending'] ?? null, fn ($q, $v) => $q->where('status', 'active')->whereNull('parent_id')->whereIn('id', Subscription::acrossTenants()->whereIn('status', ['trialing', 'active', 'past_due'])->where('period_end', '<=', now()->addDays((int) $v))->select('tenant_id'))->orderBy($end))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('name', "%{$v}%")->orWhereHas('users', fn ($u) => $u->whereLike('email', "%{$v}%"))))
            ->when($status === 'suspended', fn ($q) => $q->where('status', 'suspended'))
            ->when($status && $status !== 'suspended', fn ($q) => $q->where('status', 'active')->whereIn('id', Subscription::acrossTenants()->where('status', $status)->select('tenant_id')))
            ->latest('id');
    }

    public function saveNote(Request $request, Tenant $tenant, ?int $note = null)
    {
        $data = $request->validate(['text' => ($note ? 'sometimes|' : '').'required|string|max:3000', 'remind_on' => 'nullable|date|before:+5 years']);
        $note ? WorkspaceNote::where('tenant_id', $tenant->id)->findOrFail($note)->update($data) : WorkspaceNote::create($data + ['tenant_id' => $tenant->id, 'admin_id' => $request->user('admin')->id]);

        return $this->show($tenant);
    }

    public function deleteNote(Tenant $tenant, int $note)
    {
        WorkspaceNote::where('tenant_id', $tenant->id)->findOrFail($note)->delete();

        return $this->show($tenant);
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
            'notes' => WorkspaceNote::with('admin:id,name')->where('tenant_id', $tenant->id)->latest('id')->limit(100)->get(['id', 'text', 'remind_on', 'admin_id', 'created_at']),
            'last_used' => Quiet::last(collect([$tenant->id]))->first(), 'steps' => Quiet::steps(),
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
                $this->once($request, $tenant, Payment::class, $data);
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
        $this->context->run($tenant, fn () => DB::transaction(function () use ($data, $request, $tenant) {
            $this->once($request, $tenant, CreditTopup::class, $data);
            $this->receipt($tenant, CreditTopup::create($data + ['recorded_by' => $request->user('admin')->id]));
            Audit::alert("{$data['credits']} extra AI credits were added.", 'info', '/settings/plan');
        }));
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
    /** Money that looks as if it was entered before is only recorded when the super admin says that it is another payment. */
    private function once(Request $request, Tenant $tenant, string $model, array $data): void
    {
        if ($data['amount'] <= 0 || $request->boolean('again')) {
            return;
        }
        Tenant::whereKey($tenant->id)->lockForUpdate()->first(['id']); // Two people may save at the same moment.
        $reference = trim((string) ($data['reference'] ?? ''));
        foreach ([Payment::class, CreditTopup::class] as $kind) {
            $same = $kind::acrossTenants()->whereNull('voided_at')->where('amount', '>', 0)->where(fn ($q) => $q
                ->when($reference !== '', fn ($w) => $w->whereRaw('LOWER(reference) = ?', [mb_strtolower($reference)]))
                ->when($kind === $model, fn ($w) => $w->orWhere(fn ($x) => $x->where('tenant_id', $tenant->id)->where('amount', $data['amount'])->where('currency', $data['currency'])->whereDate('paid_on', $data['paid_on'])))
                ->when($kind !== $model && $reference === '', fn ($w) => $w->whereRaw('1 = 0')))->latest('id')->first();
            if ($same) {
                $name = $same->tenant_id === $tenant->id ? 'this workspace' : Tenant::whereKey($same->tenant_id)->value('name');
                $what = $reference !== '' && mb_strtolower((string) $same->reference) === mb_strtolower($reference) ? 'the same reference' : 'the same amount and date';
                throw ValidationException::withMessages(['again' => "A payment with {$what} is already recorded for {$name}: {$same->amount} {$same->currency}, paid on {$same->paid_on->format('j M Y')}."]);
            }
        }
    }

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
