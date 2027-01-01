<?php

namespace App\Http\Controllers\Admin;

use App\Ai\WebSearch;
use App\Billing\Business;
use App\Billing\Costs;
use App\Guard\Stop;
use App\Http\Controllers\Controller;
use App\Leads\DirectorySearch;
use App\Models\AdminLog;
use App\Models\AppError;
use App\Models\CreditTopup;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\ServiceProvider;
use App\Models\Subscription;
use App\Models\SupportRequest;
use App\Models\SyncRun;
use App\Models\Tenant;
use App\Models\WorkspaceNote;
use App\Platform\Backup;
use App\Platform\Features;
use App\Platform\Legal;
use App\Platform\LiveCheck;
use App\Platform\Opinions;
use App\Platform\Providers;
use App\Platform\Quiet;
use App\Platform\Reliability;
use App\Platform\Settings;
use App\Platform\TextQuality;
use App\Platform\Watch;
use App\Support\Csv;
use App\Support\UserError;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Overview, settings, plans and the activity log. */
class PlatformController extends Controller
{
    public function overview(Request $request)
    {
        $month = now()->startOfMonth();
        $active = fn () => Tenant::where('status', 'active')->whereNull('parent_id')->select('id');
        $ending = Subscription::acrossTenants()->with('plan:id,name', 'tenant:id,name')->whereIn('tenant_id', $active())
            ->where(fn ($q) => $q->whereIn('status', ['past_due', 'expired'])->orWhere(fn ($w) => $w->whereIn('status', ['active', 'trialing'])->where('period_end', '<=', now()->addDays(14))))->orderBy('period_end')->limit(10)->get();
        $providers = ServiceProvider::where('enabled', true)->orderBy('position')->get()->groupBy('kind');
        $ai = Business::aiUsage($month)->selectRaw('COALESCE(SUM(requests), 0) as requests, COALESCE(SUM(cost), 0) as cost')->first();

        $paid = fn ($query) => $query->whereNull('voided_at')->where('amount', '>', 0)->where('paid_on', '>=', $month->toDateString())->groupBy('currency')->selectRaw('currency, SUM(amount) as total, COUNT(*) as payments')->toBase()->get();

        return [
            'workspaces' => Subscription::acrossTenants()->whereIn('tenant_id', $active())->groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status'),
            'collected' => $paid(Payment::acrossTenants())->concat($paid(CreditTopup::acrossTenants()))->groupBy('currency')->map(fn ($r, $c) => ['currency' => $c, 'total' => $r->sum('total'), 'payments' => $r->sum('payments')])->values(),
            'ai' => ['requests' => (int) $ai->requests, 'cost' => (float) $ai->cost],
            'ending' => $ending->map(fn ($s) => ['id' => $s->tenant_id, 'name' => $s->tenant->name, 'plan' => $s->plan->name, 'status' => $s->status, 'period_end' => $s->period_end]),
            'requests' => SupportRequest::acrossTenants()->where('status', 'open')->toBase()->count(),
            'reminders' => WorkspaceNote::with('tenant:id,name')->where('remind_on', '<=', now()->toDateString())->orderBy('remind_on')->limit(10)->get()->map(fn ($n) => ['id' => $n->id, 'workspace_id' => $n->tenant_id, 'name' => $n->tenant->name, 'text' => Str::limit($n->text, 160), 'remind_on' => $n->remind_on->toDateString()]),
            'quiet' => Quiet::overview(),
            'watch' => $watch = Watch::problems(),
            'resting' => $providers->flatten()->filter->resting()->whereNotIn('id', array_column($watch, 'provider'))->values()->map->only(['kind', 'name', 'rest_reason', 'resting_until']),
            'system' => ['main' => LiveCheck::alive('main'), 'agent' => LiveCheck::alive('agent'), 'failed_jobs' => DB::table('failed_jobs')->count(), 'errors' => AppError::whereNull('solved_at')->count(), 'backup' => Backup::status() + ['on' => (bool) config('growvia.backup.enabled')], 'last_sync' => SyncRun::acrossTenants()->where('status', 'succeeded')->max('finished_at')],
            'checklist' => [
                'server' => str_starts_with((string) config('app.url'), 'https://') && LiveCheck::alive('main') && LiveCheck::alive('agent'), 'two_factor' => $request->user('admin')->hasTwoFactor(), 'billing' => (bool) config('growvia.billing.instructions'),
                'mail' => count($providers['mail'] ?? []), 'ai' => count($providers['ai'] ?? []), 'agent' => config('growvia.agent.enabled') && WebSearch::ready() && isset($providers['ai']),
                'store' => array_any(['shopify', 'etsy', 'alibaba'], Providers::ready(...)), 'channel' => array_any(Providers::CHANNELS, Providers::ready(...)), 'workspace' => Tenant::whereNotNull('onboarded_at')->exists(), 'legal' => count(Legal::current()) === count(Legal::KINDS),
            ],
        ];
    }

    public function business(Business $business)
    {
        return $business->figures();
    }

    public function saveCost(Request $request, Business $business)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m|before_or_equal:'.now()->format('Y-m'), 'currency' => 'required|string|size:3|alpha:ascii|uppercase', 'amount' => 'required|numeric|min:0|max:999999999']);
        $business->spent($data['month'], $data['currency'], (float) $data['amount']);
        AdminLog::record('winning_cost.saved', $data['month'], $data);

        return $business->figures();
    }

    public function costs(Request $request, Costs $costs)
    {
        return $costs->figures($this->month($request));
    }

    public function exportCosts(Request $request, Costs $costs)
    {
        $month = $this->month($request);

        return Csv::download("costs-{$month}.csv", ['workspace', 'plan', 'currency', 'income', 'ai_cost_usd', 'ai_cost_inr', 'left_inr'], $costs->figures($month)['rows']->map(fn ($r) => [$r['name'], $r['plan'], $r['currency'], $r['income'], $r['usd'], $r['cost'], $r['left']]));
    }

    private function month(Request $request): string
    {
        return $request->validate(['month' => 'nullable|date_format:Y-m|before_or_equal:'.now()->format('Y-m')])['month'] ?? now()->format('Y-m');
    }

    /** Parts of the app, who has them, and customers with their own choice. */
    public function features()
    {
        return [
            'features' => collect(Features::LIST)->map(fn ($f, $key) => ['key' => $key, 'name' => $f[0], 'about' => $f[1], 'who' => config("growvia.features.{$key}")])->values(),
            'plans' => Plan::orderBy('sort')->get(['slug', 'name']),
            'chosen' => Tenant::whereNull('parent_id')->whereNotNull('features')->orderBy('name')->get(['id', 'name', 'features'])->filter(fn ($t) => $t->features)->values(),
            'customers' => Tenant::whereNull('parent_id')->orderBy('name')->get(['id', 'name']), 'stopped' => (bool) config('growvia.stopped'),
        ];
    }

    /** Gives one customer a part, takes it away, or lets the general choice count again. */
    public function customerFeature(Request $request, Tenant $tenant)
    {
        $data = $request->validate(['feature' => ['required', Rule::in(array_keys(Features::LIST))], 'on' => 'present|nullable|boolean']);
        abort_if($tenant->parent_id, 404);
        $own = $tenant->features ?? [];
        $data['on'] === null ? Arr::forget($own, $data['feature']) : $own[$data['feature']] = (bool) $data['on'];
        $tenant->update(['features' => $own ?: null]);
        AdminLog::record('features.changed', $tenant->name, ['feature' => Features::LIST[$data['feature']][0], 'for this customer' => match ($data['on']) {
            null => 'like everyone', default => $data['on'] ? 'on' : 'off'
        }]);

        return $this->features();
    }

    public function stopAll(Request $request, Stop $stop)
    {
        $on = $request->validate(['stop' => 'required|boolean'])['stop'];
        $on ? $stop->stopAll() : $stop->startAll();
        AdminLog::record($on ? 'ai.stopped' : 'ai.started');

        return $this->features();
    }

    public function feedback(Request $request)
    {
        return Opinions::overview((int) ($request->validate(['days' => 'nullable|in:90,365'])['days'] ?? 90));
    }

    public function reliability(Request $request, Reliability $reliability)
    {
        return $reliability->figures((int) ($request->validate(['days' => 'nullable|in:7,30'])['days'] ?? 7));
    }

    public function texts(Request $request, TextQuality $quality)
    {
        return $quality->figures((int) ($request->validate(['days' => 'nullable|in:30,90'])['days'] ?? 30));
    }

    public function server(LiveCheck $check)
    {
        return ['checks' => $check->results()];
    }

    public function settings()
    {
        $names = ['shopify', 'woocommerce', 'etsy', 'alibaba', 'meta', 'google', 'pinterest', 'mailchimp', 'klaviyo', 'linkedin', 'youtube', 'hubspot', 'directory'];

        return [
            'values' => Settings::show(), 'address' => rtrim(config('app.url'), '/'), 'search_ready' => WebSearch::ready(),
            'status' => array_combine($names, array_map(fn ($n) => ['configured' => Providers::configured($n), 'enabled' => (bool) config("growvia.{$n}.enabled")], $names)),
        ];
    }

    public function saveSettings(Request $request, string $group)
    {
        $fields = Settings::groups()[$group] ?? abort(404);
        $input = $request->validate(['values' => 'required|array'])['values'];
        $values = $errors = [];
        // Secrets that were not touched are not sent back, so they stay as they were.
        foreach (array_intersect_key($fields, $input) as $key => $field) {
            $value = is_string($input[$key]) ? trim($input[$key]) : $input[$key];
            $value = $value === '' ? null : $value;
            $check = Validator::make(['v' => $value], ['v' => Settings::rules($field)], [], ['v' => mb_strtolower($field['label'])]);
            if ($check->fails()) {
                $errors[$key] = $check->errors()->first();
            } else {
                $values[$key] = $value === null ? null : match ($field['type']) {
                    'bool' => (bool) $value, 'int' => (int) $value, 'number' => (float) $value, default => (string) $value
                };
            }
        }
        if (($values['growvia.admin_2fa'] ?? false) && ! $request->user('admin')->hasTwoFactor()) {
            $errors['growvia.admin_2fa'] = 'Turn on two-step sign-in for your own account first.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        Settings::save($group, $values);
        if ($group === 'billing') {
            Subscription::acrossTenants()->update(['next_change_at' => now()]); // Grace and reminder dates depend on these.
        }
        AdminLog::record('settings.saved', $group, ['fields' => implode(', ', array_map(fn ($k) => $fields[$k]['label'], array_keys($values)))]);

        return $this->settings();
    }

    public function test(string $what, WebSearch $search, DirectorySearch $directory)
    {
        return ['message' => match ($what) {
            'search' => ($n = count($search->find('handmade cotton table linen shop', 5))) ? "Working. {$n} pages found." : throw new UserError('The search answered, but found nothing.'),
            'directory' => $directory->ping(),
        }];
    }

    public function plans()
    {
        $used = Tenant::whereNull('parent_id')->groupBy('plan_id')->selectRaw('plan_id, COUNT(*) as n')->toBase()->pluck('n', 'plan_id');

        return Plan::orderBy('sort')->get()->map(fn ($p) => $p->toArray() + ['workspaces' => $used[$p->id] ?? 0]);
    }

    public function savePlan(Request $request, ?Plan $plan = null)
    {
        $keys = ['stores', 'ai_credits', 'ai_daily', 'leads', 'workflows', 'members', 'workspaces', 'white_label'];
        $data = $request->validate([
            'name' => 'required|string|max:60', 'description' => 'nullable|string|max:250', 'price_inr' => 'nullable|integer|min:0|max:100000000', 'active' => 'boolean', 'sort' => 'integer|min:0|max:1000',
            'limits' => 'required|array:'.implode(',', $keys), ...array_fill_keys(array_map(fn ($k) => "limits.{$k}", $keys), 'required|integer|min:0|max:100000000'),
        ]);
        if ($plan?->exists) {
            if (! ($data['active'] ?? true) && config('growvia.billing.trial_plan') === $plan->slug) {
                throw new UserError('New workspaces start on this plan. Choose another trial plan first.');
            }
            $plan->update($data);
        } else {
            $slug = Str::slug($data['name']) ?: 'plan';
            $plan = Plan::create($data + ['slug' => Plan::where('slug', $slug)->exists() ? $slug.'-'.Str::lower(Str::random(4)) : $slug]);
        }
        AdminLog::record('plan.saved', $plan->name);

        return $this->plans();
    }

    public function activity()
    {
        return AdminLog::with('admin:id,name')->latest('id')->simplePaginate(40);
    }
}
