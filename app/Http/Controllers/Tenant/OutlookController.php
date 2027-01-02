<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Growth\Cash;
use App\Growth\Decisions;
use App\Growth\Ideas;
use App\Http\Controllers\Controller;
use App\Models\CashEntry;
use App\Models\Decision;
use App\Models\Idea;
use App\Models\Product;
use App\Models\SearchFigure;
use App\Models\Task;
use App\Reports\Chances;
use App\Reports\Forecast;
use App\Reports\Risks;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What may come: forecast, chances, risks, decisions, money and new products. */
class OutlookController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function forecast()
    {
        $t = $this->context->tenant();

        return Forecast::shop($t) + ['goal' => isset($t->goals['sales']) ? ['amount' => $t->goals['sales'], 'currency' => $t->goals['currency'] ?? 'INR'] : null];
    }

    public function products()
    {
        return Forecast::products($this->context->tenant());
    }

    public function exact()
    {
        return Forecast::exact();
    }

    public function risks()
    {
        $t = $this->context->tenant();

        return ['items' => Risks::find($t, $this->context->can('workspace.manage')), 'share' => $t->outlook['share'] ?? Risks::SHARE, 'lead_days' => $t->outlook['lead_days'] ?? Forecast::LEAD];
    }

    public function chances()
    {
        return ['items' => Chances::find($this->context->tenant()), 'points' => Chances::POINTS,
            'before' => Decision::whereNotNull('key')->where('status', '!=', 'no')->latest('id')->limit(6)->get(['id', 'title', 'low', 'high', 'currency', 'before', 'after', 'result', 'status', 'note', 'check_on'])];
    }

    /** Limits and times. Only what is sent changes. */
    public function settings(Request $request)
    {
        $d = $request->validate(['lead_days' => 'sometimes|integer|between:1,365', 'share' => 'sometimes|integer|between:10,100', 'balance' => 'sometimes|nullable|numeric|between:-999999999999,999999999999', 'cash_min' => 'sometimes|nullable|numeric|between:0,999999999999', 'count_sales' => 'sometimes|boolean']);
        $t = $this->context->tenant();
        if (array_key_exists('balance', $d)) {
            $d['balance_on'] = $d['balance'] === null ? null : now($t->timezone)->toDateString();
        }
        $t->update(['outlook' => array_filter($d + ($t->outlook ?? []), fn ($v) => $v !== null)]);
        Audit::log('outlook.changed', implode(', ', array_keys($d)));

        return response()->noContent();
    }

    public function decisions()
    {
        return Decision::with(['product:id,title', 'user:id,name'])->latest('id')->paginate(20);
    }

    public function help(Request $request)
    {
        $d = $request->validate(['product' => 'required|integer', 'about' => 'required|in:stock,price']);

        return Decisions::help(Product::findOrFail($d['product']), $d['about'], $this->context->tenant(), $this->context->can('workspace.manage'));
    }

    public function decide(Request $request)
    {
        $money = 'nullable|numeric|between:-999999999999,999999999999';
        $d = $request->validate([
            'title' => 'required|string|max:300', 'choice' => 'present|nullable|string|max:200', 'why' => 'nullable|string|max:500', 'key' => 'nullable|string|max:150', 'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $this->context->id())],
            'options' => 'nullable|array|max:6', 'options.*.name' => 'required|string|max:200', 'options.*.likely' => $money, 'options.*.bad' => $money, 'options.*.money' => $money, 'low' => $money, 'high' => $money, 'currency' => 'nullable|string|size:3|alpha:ascii|uppercase',
            'task' => 'boolean', 'link' => ['nullable', 'string', 'max:200', 'regex:#^/(?!/)[a-z0-9/?=&_-]*$#i'],
        ]);

        return response()->json(Decisions::save($d + ['choice' => null], $request->user()->id)->only(['id']), 201);
    }

    public function judge(Request $request, Decision $decision)
    {
        Decisions::judge($decision, $request->validate(['result' => 'required|in:better,same,worse'])['result']);

        return response()->noContent();
    }

    public function forget(Decision $decision)
    {
        $decision->delete();
        Audit::log('decision.deleted', $decision->title);

        return response()->noContent();
    }

    public function money()
    {
        return Cash::plan($this->context->tenant()) + ['fees' => Cash::fees(), 'entries' => CashEntry::orderBy('day')->orderBy('id')->get()];
    }

    public function entry(Request $request, ?CashEntry $entry = null)
    {
        $d = $request->validate(['name' => 'required|string|max:120', 'amount' => 'required|numeric|between:-999999999999,999999999999|not_in:0', 'day' => 'required|date_format:Y-m-d', 'every' => 'required|in:once,week,month']);
        $entry?->exists ? $entry->update($d) : abort_if(CashEntry::count() >= 200, 422, 'You have 200 entries. Delete old ones first.');
        $entry = $entry?->exists ? $entry : CashEntry::create($d);
        Audit::log('money.entered', $entry->name);

        return response()->json(['id' => $entry->id]);
    }

    public function removeEntry(CashEntry $entry)
    {
        $entry->delete();
        Audit::log('money.removed', $entry->name);

        return response()->noContent();
    }

    public function ideas()
    {
        $t = $this->context->tenant();
        $seen = Ideas::seen();
        $list = Idea::where('status', '!=', 'no')->latest('id')->limit(60)->get()->map(fn ($i) => $i->only(['id', 'kind', 'name', 'why', 'source', 'fits', 'cost', 'price', 'status']) + ['counted' => Ideas::measure($i, $t, $seen)])->sortByDesc(fn ($i) => $i['counted']['score'])->values();

        return ['items' => $list, 'currency' => $seen['currency'], 'has' => ['search' => $seen['searched'] !== [], 'shops' => count($seen['shops']), 'fees' => $t->pricing !== null], 'credits' => Ideas::CREDITS];
    }

    public function gaps()
    {
        return ['items' => Ideas::gaps(), 'has_search' => SearchFigure::where('kind', 'word')->exists()];
    }

    public function findIdeas(Request $request, Ideas $ideas, AiRouter $ai, Prompts $prompts)
    {
        return ['found' => $ideas->look($ai, $prompts, $request->validate(['wish' => 'nullable|string|max:300'])['wish'] ?? null)];
    }

    /** The product scanner: a name is enough, a cost makes it useful. */
    public function idea(Request $request, ?Idea $idea = null)
    {
        $d = $request->validate(['name' => [$idea?->exists ? 'sometimes' : 'required', 'string', 'min:3', 'max:150'], 'kind' => 'sometimes|in:product,niche', 'cost' => 'sometimes|nullable|numeric|between:0,99999999', 'price' => 'sometimes|nullable|numeric|between:0.01,99999999', 'fits' => 'sometimes|nullable|integer|between:1,5', 'status' => 'sometimes|in:open,planned,no']);
        $t = $this->context->tenant();
        if ($idea?->exists) {
            $plan = ($d['status'] ?? null) === 'planned' && $idea->status !== 'planned';
            $idea->update($d);
            if ($plan) {
                Task::create(['type' => 'idea', 'title' => mb_substr("Plan the new product: {$idea->name}", 0, 250), 'details' => 'Ask a supplier for a price and a sample. Then enter the cost at the idea and look at what stays.', 'link' => '/new-products']);
            }
        } else {
            abort_if(Idea::where('status', '!=', 'no')->count() >= 60, 422, 'You have 60 ideas. Remove some first.');
            $idea = Idea::create($d + ['kind' => 'product', 'source' => 'you']);
        }

        return response()->json(['id' => $idea->id, 'counted' => Ideas::measure($idea, $t)]);
    }
}
