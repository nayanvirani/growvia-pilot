<?php

namespace App\Http\Controllers\Tenant;

use App\Billing\Billing;
use App\Billing\PlanLimits;
use App\Channels\Channels;
use App\Http\Controllers\Controller;
use App\Leads\Leads;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\Announcement;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Problem;
use App\Models\Product;
use App\Models\Report;
use App\Models\Store;
use App\Models\Task;
use App\Models\WorkflowRun;
use App\Notifications\TaskAssigned;
use App\Platform\Features;
use App\Platform\Opinions;
use App\Platform\Trouble;
use App\Reports\Briefing;
use App\Reports\Buyers;
use App\Reports\Funnel;
use App\Reports\Metrics;
use App\Reports\Problems;
use App\Reports\Rates;
use App\Reports\Sales;
use App\Reports\Unusual;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\Csv;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Command Center, notices, tasks and analytics. */
class HomeController extends Controller
{
    private const NEWS = ['id', 'title', 'body', 'link', 'tone', 'created_at'];

    public function index(Request $request, PlanLimits $limits, TenantContext $context)
    {
        $week = now()->subDays(7);

        return [
            'brief' => Briefing::today($context->tenant()), 'unusual' => Unusual::last($context->tenant()), 'ask_feedback' => Opinions::due($context->tenant(), $request->user()),
            'products' => Metrics::counts(Product::class, ['total' => '1 = 1', 'weak' => 'score < 50']),
            'leads' => Metrics::counts(Lead::class, ['total' => "status <> 'suppressed'", 'qualified' => "status = 'qualified'"]),
            'content' => Metrics::counts(ContentItem::class, ['open' => "status IN ('draft', 'review', 'approved')", 'scheduled' => "status = 'scheduled'"]),
            'runs' => Metrics::counts(WorkflowRun::class, ['total' => 'created_at >= ?', 'failed' => "status = 'failed' AND created_at >= ?"], [$week, $week]),
            'tasks' => Metrics::counts(Task::class, ['open' => "status = 'open'", 'due' => "status = 'open' AND due_on <= ?"], [now()->toDateString()]),
            'pending' => Approval::open()->count(),
            'approvals' => Approval::open()->orderByDesc('risk')->latest('id')->limit(4)->get(['id', 'title', 'action_type']),
            'weakest' => Product::where('score', '<', 80)->orderBy('score')->limit(4)->get(['id', 'title', 'score', 'images']),
            'connections' => [
                ...Store::where('status', '!=', 'disconnected')->get(['id', 'name', 'platform', 'status', 'last_synced_at'])->map(fn ($s) => $s->only(['name', 'status']) + ['kind' => $s->platform, 'at' => $s->last_synced_at]),
                ...ChannelAccount::get(['id', 'name', 'provider', 'status', 'synced_at'])->map(fn ($a) => $a->only(['name', 'status']) + ['kind' => $a->provider, 'at' => $a->synced_at]),
            ],
            'usage' => $limits->summary(),
            'agent' => AgentRun::latest('id')->first(['id', 'kind', 'title', 'status', 'steps']),
        ];
    }

    /** Small and frequent: the frame around every page reads it. */
    public function notices(TenantContext $context, Billing $billing)
    {
        $sub = $billing->current($context->tenant());

        return [
            'plan' => $sub->notice() + ['managed' => $context->tenant()->parent_id !== null],
            'broken' => Trouble::broken(),
            'stopped' => $context->tenant()->stopped_at ? ['at' => $context->tenant()->stopped_at, 'by' => $context->tenant()->stopped_by] : null, 'provider_stopped' => (bool) config('growvia.stopped'),
            'problems' => Features::on('problems', $context->tenant()) ? Problem::where('status', 'open')->count() : 0,
            'pending' => Approval::open()->count(), 'unread' => Alert::whereNull('read_at')->count(),
            'items' => Alert::latest('id')->limit(15)->get(['id', 'level', 'message', 'link', 'read_at', 'created_at']),
            'news' => Announcement::visibleTo($context->tenant())->whereDoesntHave('readers', fn ($q) => $q->whereKey(auth()->id()))->latest('id')->limit(3)->get(self::NEWS),
            'working' => config('queue.default') === 'sync' || (int) Cache::get('worker:main', 0) > now()->subMinutes(5)->getTimestamp(),
            'to_connect' => (Store::whereNotIn('platform', ['web'])->where('status', 'connected')->exists() ? 0 : 1) + (ChannelAccount::where('status', 'connected')->exists() ? 0 : 1),
        ];
    }

    /** Older messages from the platform, on the Help page. */
    public function news(TenantContext $context)
    {
        return Announcement::visibleTo($context->tenant())->latest('id')->limit(10)->get(self::NEWS);
    }

    public function readNews(Request $request, TenantContext $context, int $id)
    {
        Announcement::visibleTo($context->tenant())->findOrFail($id);
        DB::table('announcement_reads')->insertOrIgnore(['announcement_id' => $id, 'user_id' => $request->user()->id, 'read_at' => now()]);

        return response()->noContent();
    }

    public function read()
    {
        Alert::whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function tasks(Request $request)
    {
        $f = $request->validate(['status' => 'nullable|in:open,done', 'mine' => 'nullable|boolean']);
        $status = $f['status'] ?? 'open';

        return Task::with('user:id,name')->where('status', $status)->when($f['mine'] ?? false, fn ($q) => $q->where('user_id', $request->user()->id))->when($status === 'open', fn ($q) => $q->orderByRaw('CASE WHEN due_on IS NULL THEN 1 ELSE 0 END')->orderBy('due_on'))->latest('id')->simplePaginate(50);
    }

    /** Names only: enough to give somebody a task. */
    public function people(TenantContext $context)
    {
        return $context->tenant()->users()->orderBy('name')->get(['users.id', 'users.name'])->map(fn ($u) => $u->only(['id', 'name']) + ['manager' => in_array($u->pivot->role, ['owner', 'admin'], true)]);
    }

    public function deleteTask(Task $task)
    {
        $task->delete();
        Audit::log('task.deleted', $task->title);

        return response()->noContent();
    }

    public function saveTask(Request $request, Leads $leads, TenantContext $context, ?Task $task = null)
    {
        $new = ! $task?->exists;
        $data = $request->validate(['title' => ($new ? '' : 'sometimes|').'required|string|max:250', 'details' => 'nullable|string|max:5000', 'due_on' => 'nullable|date', 'status' => 'sometimes|in:open,done', 'user_id' => ['nullable', 'integer', Rule::exists('tenant_user', 'user_id')->where('tenant_id', $context->id())]], ['user_id.exists' => 'This person is not in your team.']);
        $before = $task?->user_id;
        $task = $new ? Task::create($data)->refresh() : tap($task)->update($data);
        if ($task->user_id && $task->user_id !== $before && $task->user_id !== $request->user()->id && $task->status === 'open') {
            rescue(fn () => $task->user->notify((new TaskAssigned($context->tenant()->name, $request->user()->name, $task->title, $task->due_on?->format('j M Y')))->brandedFor($context->tenant())));
        }
        if ($new) {
            return $task;
        }
        if ($task->wasChanged('status') && $task->status === 'done') {
            $leads->taskDone($task);
            Problems::taskDone($task);
        }

        return $task;
    }

    public function analytics(Request $request, TenantContext $context)
    {
        $tz = $context->tenant()->timezone;
        $f = $request->validate([
            'days' => 'nullable|in:7,30,91', 'from' => 'nullable|required_with:to|date_format:Y-m-d|after:-5 years|before_or_equal:'.now($tz)->toDateString(), 'to' => 'nullable|required_with:from|date_format:Y-m-d|after_or_equal:from', 'brand' => 'nullable|string|max:120',
            'store' => 'nullable|integer', 'product' => 'nullable|integer', 'in' => 'nullable|string|size:3',
        ], ['from.before_or_equal' => 'The first day cannot be in the future.', 'to.after_or_equal' => 'The last day must not be before the first day.']);
        $store = isset($f['store']) ? Store::findOrFail($f['store'])->id : null;

        $sales = Sales::period((int) ($f['days'] ?? 30), $tz, $store, isset($f['from']) ? [$f['from'], $f['to']] : null, $f['brand'] ?? null, $product = isset($f['product']) ? Product::findOrFail($f['product']) : null);

        return [
            'scores' => Metrics::counts(Product::class, ['good' => 'score >= 80', 'fair' => 'score >= 50 AND score < 80', 'weak' => 'score < 50']),
            'channels' => Channels::results(),
            'sales' => $sales + ['together' => Features::on('rates', $context->tenant()) ? Rates::together($sales['currencies'], $f['in'] ?? null) : null],
            'brands' => Product::whereNotNull('brand')->distinct()->orderBy('brand')->limit(200)->pluck('brand'), 'products' => collect(Sales::products())->when($product, fn ($all) => $all->push($product->only(['id', 'title']))->unique('id'))->values(), 'stores' => Store::where('status', '!=', 'disconnected')->orderBy('name')->get(['id', 'name']), 'funnel' => Funnel::show(),
            'listings' => Sales::listings(),
            'has_orders' => Store::whereIn('platform', Markets::with('orders'))->where('status', 'connected')->exists(),
            'reports' => Report::latest('id')->limit(18)->get(),
        ];
    }

    public function report(Metrics $metrics)
    {
        return response()->json($metrics->weekly(), 201);
    }

    public function buyers(TenantContext $context)
    {
        return Buyers::overview($context->tenant()->timezone);
    }

    public function exportReports()
    {
        return Csv::download('reports.csv', ['kind', 'from', 'to', 'figure', 'this_time', 'time_before'], (function () {
            foreach (Report::latest('id')->lazy() as $r) {
                foreach ($r->metrics['compare'] as $label => [$now, $before]) {
                    yield [$r->kind, $r->period_start->toDateString(), $r->period_end->toDateString(), $label, $now, $before];
                }
            }
        })());
    }
}
