<?php

namespace App\Http\Controllers\Tenant;

use App\Billing\Billing;
use App\Billing\PlanLimits;
use App\Billing\Receipt;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CreditTopup;
use App\Models\Invitation;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Task;
use App\Models\Tenant;
use App\Notifications\WorkspaceInvitation;
use App\Platform\Providers;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class WorkspaceController extends Controller
{
    private const EXPORTED = ['Problem', 'Document', 'Decision', 'CashEntry', 'Idea', 'Scenario', 'Target', 'Purchase', 'Launch', 'Country', 'Meeting', 'LeadMail', 'SocialMessage', 'Enquiry', 'Promotion', 'AdWord', 'ReportUpload', 'ProductReturn', 'ListingFigure', 'Review', 'SetPart', 'Competitor', 'CompetitorChange', 'PageCheck', 'PageReview', 'ShopFact', 'WeekPlan', 'Question', 'Feedback', 'Experiment', 'SearchFigure', 'SplitTest', 'SplitVisitor', 'Store', 'Product', 'Order', 'OrderItem', 'BrandProfile', 'ResearchProject', 'Icp', 'Lead', 'LeadSource', 'LeadEvent', 'Suppression', 'Campaign', 'CampaignMetric', 'Payment', 'ContentItem', 'Task', 'Workflow', 'WorkflowVersion', 'Approval', 'Report', 'AgentRun', 'AiUsage', 'Contact', 'GroupMail', 'GroupMailPerson', 'AutoMail', 'Basket', 'CreditTopup', 'Picture', 'SupportRequest', 'ContentComment', 'ContentVersion', 'MonthFigure', 'TextRating', 'Keyword'];

    public function __construct(private TenantContext $context) {}

    public function store(Request $request, Workspaces $workspaces)
    {
        $data = $request->validate(['name' => 'required|string|max:120']);
        // One free trial per owner. More workspaces are client workspaces of an agency plan.
        if ($request->user()->tenants()->wherePivot('role', 'owner')->whereNull('parent_id')->exists()) {
            throw new UserError('You already own a workspace. With an agency plan you can add client workspaces under Settings, Clients.');
        }

        return response()->json(['id' => $workspaces->create($request->user(), $data['name'])->id], 201);
    }

    public function show()
    {
        return $this->context->tenant()->only(['id', 'name', 'timezone', 'profile', 'shop_url', 'onboarded_at', 'weekly_report', 'monthly_report', 'daily_brief', 'daily_brief_mail', 'approval_reminder', 'kind']) + ['kept' => config('growvia.retention')];
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:120', 'timezone' => 'sometimes|required|timezone', 'weekly_report' => 'boolean', 'monthly_report' => 'boolean', 'daily_brief' => 'sometimes|required|in:off,home,ai', 'daily_brief_mail' => 'boolean', 'approval_reminder' => 'boolean', 'billing_details' => 'nullable|string|max:1000', 'onboarded' => 'boolean', 'kind' => 'sometimes|nullable|in:shop,export,marketplace,agency',
            'profile' => 'sometimes|array:products,countries,language', 'profile.products' => 'nullable|string|max:1000', 'profile.language' => 'nullable|string|max:60', 'profile.countries' => 'array|max:50', 'profile.countries.*' => 'string|max:80',
        ]);
        $tenant = $this->context->tenant();
        if ($data['onboarded'] ?? false) {
            $tenant->onboarded_at ??= now();
        }
        if (isset($data['profile'])) {
            $data['profile'] += $tenant->profile ?? []; // What the agent learned besides these fields is kept.
        }
        $tenant->fill(array_diff_key($data, ['onboarded' => 1]))->save();
        if ($tenant->wasChanged('timezone')) {
            app(Billing::class)->refresh($tenant); // Cycles start and end at local midnight.
        }
        Audit::log('workspace.updated', $tenant->name);

        return $this->show();
    }

    /** Decides what the agent does first. */
    public function kind(Request $request)
    {
        $this->context->tenant()->update($request->validate(['kind' => 'required_without:sells|in:shop,export,marketplace,agency', 'sells' => 'sometimes|array|max:25', 'sells.*' => ['distinct', Rule::in([...Providers::STORES, 'indiamart', ...array_keys(Markets::REPORTS)])]]));

        return $this->show();
    }

    public function members(PlanLimits $limits)
    {
        return [
            'members' => $this->context->tenant()->users()->orderBy('name')->get()->map(fn ($u) => $u->only(['id', 'name', 'email']) + ['role' => $u->pivot->role, 'two_factor' => $u->hasTwoFactor(), 'credit_limit' => $u->pivot->credit_limit, 'spend_limit' => $u->pivot->spend_limit === null ? null : (float) $u->pivot->spend_limit, 'spend_currency' => $u->pivot->spend_currency, 'own' => $u->pivot->role !== 'owner' && $u->pivot->abilities !== null, 'abilities' => TenantContext::abilities($u->pivot->role, $u->pivot->abilities), 'credits' => $limits->personCredits($u->id)]),
            'invitations' => Invitation::whereNull('accepted_at')->where('expires_at', '>', now())->latest('id')->get(['id', 'email', 'role', 'expires_at']),
        ];
    }

    public function invite(Request $request, PlanLimits $limits)
    {
        $data = $request->validate(['email' => 'required|email|max:190', 'role' => ['required', Rule::in(['admin', 'approver', 'marketer', 'analyst', 'readonly'])]]);
        $this->assertMine(config('growvia.roles')[$data['role']]);
        $data['email'] = mb_strtolower($data['email']);
        $tenant = $this->context->tenant();
        if ($tenant->users()->where('email', $data['email'])->exists()) {
            throw new UserError('This person is already in your team.');
        }
        Invitation::where('email', $data['email'])->whereNull('accepted_at')->delete();
        $token = Str::random(48);
        $limits->within('members', fn () => Invitation::create($data + ['token_hash' => hash('sha256', $token), 'invited_by' => $request->user()->id, 'expires_at' => now()->addDays(7)]));
        $url = url("/invite/{$token}");
        Notification::route('mail', $data['email'])->notify((new WorkspaceInvitation($tenant->name, ['readonly' => 'a viewer', 'approver' => 'somebody who approves'][$data['role']] ?? $data['role'], $url))->brandedFor($tenant));
        Audit::log('member.invited', $data['email'], ['role' => $data['role']]);

        // Shown once, so it can also be shared by hand.
        return response()->json(['url' => $url], 201);
    }

    public function cancelInvite(Invitation $invitation)
    {
        $invitation->delete();
        Audit::log('member.invite_cancelled', $invitation->email);

        return response()->noContent();
    }

    public function updateMember(Request $request, Workspaces $workspaces, int $user)
    {
        $data = $request->validate(['role' => ['required', Rule::in(array_keys(config('growvia.roles')))]]);
        DB::transaction(function () use ($user, $data, $workspaces) {
            $member = $this->member($user, $data['role']);
            $data['role'] === 'owner' || $this->assertMine(config('growvia.roles')[$data['role']]);
            $this->context->tenant()->users()->updateExistingPivot($user, $data + ['abilities' => null]);
            Audit::log('member.role_changed', $member->email, $data);
            $workspaces->follow($this->context->tenant(), $member, $data['role']);
        });

        return response()->noContent();
    }

    /** What one person may do, whatever the role says. Empty: as the role. */
    public function memberAbilities(Request $request, int $user)
    {
        $this->context->tenant()->users()->findOrFail($user);
        $data = $request->validate(['abilities' => 'present|nullable|array', 'abilities.*' => ['distinct', Rule::in(config('growvia.roles')['admin'])]]);
        abort_if($user === $request->user()->id, 403, 'You cannot change your own permissions.');
        DB::transaction(function () use ($user, $data) {
            $member = $this->member($user, null, stays: true);
            if ($member->pivot->role === 'owner') {
                throw new UserError('An owner can do everything. Choose another role first.');
            }
            $this->assertMine($data['abilities'] ?? config('growvia.roles')[$member->pivot->role]);
            $this->context->tenant()->users()->updateExistingPivot($user, ['abilities' => $data['abilities'] === null ? null : array_values($data['abilities'])]);
            Audit::log('member.permissions_changed', $member->email, ['abilities' => $data['abilities'] === null ? 'as the role' : implode(', ', $data['abilities'])]);
        });

        return response()->noContent();
    }

    /** Nobody can give away, or take from somebody, what they may not do themselves. */
    private function assertMine(array $abilities): void
    {
        abort_unless(array_all($abilities, fn ($a) => $a === '*' ? $this->context->role() === 'owner' : $this->context->can($a)), 403, 'You can only give and change permissions that you have yourself.');
    }

    /** How many AI credits this person may use in a month, and what one approval may cost. Empty: no limit of its own. */
    public function memberLimit(Request $request, int $user)
    {
        $member = $this->context->tenant()->users()->findOrFail($user);
        $data = $request->validate(['credit_limit' => 'present|nullable|integer|min:0|max:1000000', 'spend_limit' => 'sometimes|nullable|numeric|min:0|max:999999999', 'spend_currency' => 'required_with:spend_limit|nullable|string|size:3|alpha'], ['spend_currency.required_with' => 'Enter the currency, such as INR.']);
        if (array_key_exists('spend_limit', $data)) {
            $data['spend_currency'] = $data['spend_limit'] === null ? null : strtoupper($data['spend_currency']);
            $own = $this->context->tenant()->users()->find($request->user()->id)?->pivot->spend_limit;
            $same = $data['spend_limit'] === null ? $member->pivot->spend_limit === null : (float) $member->pivot->spend_limit === (float) $data['spend_limit'] && $member->pivot->spend_currency === $data['spend_currency'];
            abort_if(! $same && $this->context->role() !== 'owner' && ($user === $request->user()->id || $own !== null), 403, 'Only an owner can change this limit of money.');
            if ($member->pivot->role === 'owner' && $data['spend_limit'] !== null) {
                throw new UserError('An owner can approve everything. Choose another role first.');
            }
        }
        abort_if($member->pivot->role === 'owner' && $this->context->role() !== 'owner', 403, 'Only an owner can change owners.');
        $this->context->tenant()->users()->updateExistingPivot($user, $data);
        Audit::log('member.credit_limit', $member->email, $data);

        return response()->noContent();
    }

    public function removeMember(Workspaces $workspaces, int $user)
    {
        DB::transaction(function () use ($user, $workspaces) {
            $member = $this->member($user, null);
            $this->context->tenant()->users()->detach($user);
            Task::where('user_id', $user)->update(['user_id' => null]); // Somebody else can take them over.
            Audit::log('member.removed', $member->email);
            $workspaces->follow($this->context->tenant(), $member, null);
        });

        return response()->noContent();
    }

    /** Only owners change owners, and one owner always stays. */
    private function member(int $id, ?string $newRole, bool $stays = false)
    {
        // One change at a time, so two owners cannot remove each other.
        Tenant::whereKey($this->context->id())->lockForUpdate()->first(['id']);
        $users = fn () => $this->context->tenant()->users();
        $member = $users()->findOrFail($id);
        $isOwner = $member->pivot->role === 'owner';
        abort_if(($isOwner || $newRole === 'owner') && $this->context->role() !== 'owner', 403, 'Only an owner can change owners.');
        $isOwner || $this->assertMine(TenantContext::abilities($member->pivot->role, $member->pivot->abilities));
        if (! $stays && $isOwner && $newRole !== 'owner' && $users()->wherePivot('role', 'owner')->count() < 2) {
            throw new UserError('A workspace needs at least one owner.');
        }

        return $member;
    }

    public function billing(PlanLimits $limits)
    {
        if ($this->context->tenant()->parent_id) {
            // Prices and payments are between the agency and the platform.
            return ['managed_by' => $this->context->tenant()->brand()['name'] ?? $this->context->tenant()->root()->name];
        }

        // What the shop pays is not for every team member.
        $manages = $this->context->can('workspace.manage');

        return [
            'managed_by' => null, 'billing_details' => $manages ? $this->context->tenant()->billing_details : null, 'topups' => ! $manages ? [] : CreditTopup::whereNull('voided_at')->latest('paid_on')->latest('id')->get(['id', 'credits', 'amount', 'currency', 'method', 'reference', 'paid_on']),
            'subscription' => ($sub = Subscription::with('plan')->firstOrFail())->notice() + ['plan' => $sub->plan], 'usage' => $limits->summary(),
            'plans' => Plan::where('active', true)->orderBy('sort')->get(['id', 'name', 'price_inr', 'description', 'limits']),
            'payments' => ! $manages ? [] : Payment::with('plan:id,name')->whereNull('voided_at')->latest('cycle_start')->latest('id')->get(['id', 'plan_id', 'amount', 'currency', 'method', 'reference', 'paid_on', 'cycle_start', 'cycle_end']),
            'instructions' => config('growvia.billing.instructions'), 'support_email' => config('growvia.support_email'),
        ];
    }

    public function receipt(string $kind, int $id)
    {
        return Receipt::of($this->context->tenant(), $kind, $id);
    }

    public function activity()
    {
        return AuditLog::with('actor:id,name')->latest('id')->simplePaginate(40);
    }

    /** Written row by row, so a large workspace does not fill the memory. */
    public function export()
    {
        Audit::log('workspace.exported');
        $tenant = $this->context->tenant();

        return response()->streamDownload(fn () => $this->context->run($tenant, function () {
            $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            echo '{"workspace":'.$json($this->show()).',"exported_at":'.$json(now()->toIso8601String());
            foreach (self::EXPORTED as $model) {
                $class = "App\\Models\\{$model}";
                echo ',"'.(new $class)->getTable().'":[';
                foreach ($class::query()->lazyById(500) as $i => $row) {
                    echo ($i ? ',' : '').$json($row);
                }
                echo ']';
            }
            echo '}';
        }), 'workspace-export.json', ['Content-Type' => 'application/json']);
    }

    public function destroy(Request $request, Workspaces $workspaces)
    {
        abort_unless($this->context->role() === 'owner', 403, 'Only an owner can delete the workspace.');
        $request->validate(['password' => 'required|current_password:web', 'name' => ['required', Rule::in([$this->context->tenant()->name])]]);
        $workspaces->delete($this->context->tenant());

        return response()->noContent();
    }
}
