<?php

namespace App\Http\Controllers\Tenant;

use App\Approvals\Approvals;
use App\Catalog\Prices;
use App\Growth\AdStart;
use App\Growth\Budget;
use App\Growth\Everywhere;
use App\Growth\Scenarios;
use App\Growth\ShopModel;
use App\Growth\Targets;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Scenario;
use App\Models\Store;
use App\Models\Target;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Try before you do: what if, the model behind it, the ad budget, goals with plans, and one price for many places. */
class TryController extends Controller
{
    public function __construct(private TenantContext $context) {}

    /** @return array{0: string, 1: array} */
    private function input(Request $request): array
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(Scenarios::KINDS))]])['kind'];
        $money = 'required|numeric|between:0,99999999';
        $d = $request->validate(match ($kind) {
            'price' => ['product' => 'required|integer', 'price' => 'required|numeric|between:0.01,99999999'],
            'ads' => ['source' => 'required|string|max:60', 'amount' => 'required|numeric|between:0,999999999'],
            'delivery' => ['fee' => $money, 'from' => 'required|numeric|between:1,99999999'],
            'launch' => ['name' => 'required|string|max:150', 'price' => 'required|numeric|between:0.01,99999999', 'cost' => $money, 'pieces' => 'required|integer|between:1,1000000', 'ads' => 'nullable|numeric|between:0,99999999', 'expect' => 'nullable|integer|between:1,1000000'],
            'country' => ['product' => 'required|integer', 'country' => ['required', Rule::in(array_keys(AdStart::COUNTRIES))], 'price' => 'required|numeric|between:0.01,99999999', 'delivery' => $money, 'duty' => 'nullable|numeric|between:0,200', 'once' => 'nullable|numeric|between:0,99999999', 'expect' => 'nullable|integer|between:1,1000000'],
        });

        return [$kind, $d];
    }

    public function start(Budget $budget)
    {
        $currency = Prices::rules($this->context->tenant())['currency'];

        return ['currency' => $currency, 'countries' => array_map(fn ($c) => $c[0], AdStart::COUNTRIES),
            'ads' => $budget->rows($currency)->groupBy('source')->map(fn ($g, $key) => ['key' => $key, 'name' => $g[0]['from'], 'spend' => round($g->sum('spend'))])->values()];
    }

    public function count(Request $request)
    {
        return Scenarios::count(...[...$this->input($request), $this->context->tenant()]);
    }

    public function saved()
    {
        return Scenario::with('product:id,title')->latest('id')->limit(Scenarios::MOST)->get();
    }

    public function save(Request $request)
    {
        return response()->json(Scenarios::save(...[...$this->input($request), $this->context->tenant(), $request->user()->id])->only(['id']), 201);
    }

    public function begin(Request $request, Approvals $approvals, Scenario $scenario)
    {
        return ['as' => Scenarios::start($scenario, $approvals, $request->user()->id)];
    }

    public function judge(Request $request, Scenario $scenario)
    {
        Scenarios::judge($scenario, $request->validate(['came' => 'required|in:in,less,more'])['came']);

        return response()->noContent();
    }

    public function forget(Scenario $scenario)
    {
        $scenario->delete();
        Audit::log('scenario.deleted', $scenario->title);

        return response()->noContent();
    }

    public function model()
    {
        return ShopModel::show($this->context->tenant(), $this->context->can('workspace.manage'));
    }

    /** Somebody looked at the figures and says they are right, or enters how much the team can pack. */
    public function checked(Request $request)
    {
        $d = $request->validate(['pack' => 'sometimes|nullable|integer|between:1,100000', 'right' => 'sometimes|accepted']);
        $t = $this->context->tenant();
        $new = (array_key_exists('pack', $d) ? ['pack' => $d['pack']] : []) + (isset($d['right']) ? ['model_on' => now($t->timezone)->toDateString()] : []);
        $t->update(['outlook' => array_filter($new + ($t->outlook ?? []), fn ($v) => $v !== null)]);
        Audit::log('model.checked');

        return response()->noContent();
    }

    /* ---------- ad budget ---------- */
    public function budget(Budget $budget)
    {
        return $budget->show($this->context->tenant());
    }

    private function amounts(Request $request): array
    {
        $d = $request->validate(['amounts' => 'required|array|min:1|max:40', 'amounts.*.id' => 'required|integer|distinct', 'amounts.*.amount' => 'required|numeric|between:0,999999999']);

        return array_map(floatval(...), array_column($d['amounts'], 'amount', 'id'));
    }

    public function countBudget(Request $request, Budget $budget)
    {
        return $budget->show($this->context->tenant(), $this->amounts($request));
    }

    public function askBudget(Request $request, Budget $budget)
    {
        return $budget->ask($this->context->tenant(), $this->amounts($request), $request->user()->id);
    }

    /* ---------- goals ---------- */
    public function targets()
    {
        $t = $this->context->tenant();

        return ['items' => (new Targets($t))->all(), 'currency' => Prices::rules($t)['currency'], 'stores' => Store::where('status', '!=', 'disconnected')->orderBy('name')->get(['id', 'name']),
            'months' => [now($t->timezone)->startOfMonth()->toDateString(), now($t->timezone)->startOfMonth()->addMonth()->toDateString()]];
    }

    public function target(Target $target)
    {
        return (new Targets($this->context->tenant()))->plan($target);
    }

    public function saveTarget(Request $request, ?Target $target = null)
    {
        $here = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('tenant_id', $this->context->id())];
        $d = $request->validate(['amount' => 'required|numeric|between:1,999999999999'] + ($target?->exists ? [] : ['month' => 'required|date_format:Y-m-d', 'store_id' => $here('stores'), 'product_id' => [...$here('products'), 'prohibits:store_id']]));

        return response()->json(['id' => (new Targets($this->context->tenant()))->save($d, $target?->exists ? $target : null)->id]);
    }

    public function startTarget(Request $request, Target $target)
    {
        $d = $request->validate(['steps' => 'required|array|min:1|max:10', 'steps.*' => 'string|max:150']);
        (new Targets($this->context->tenant()))->start($target, $d['steps'], $request->user()->id);

        return response()->noContent();
    }

    public function forgetTarget(Target $target)
    {
        $target->delete();
        Audit::log('target.deleted');

        return response()->noContent();
    }

    /* ---------- one price for many places ---------- */
    public function places(Product $product)
    {
        return ['product' => $product->only(['id', 'title', 'price', 'currency']), 'places' => Everywhere::places($product, $this->context->tenant())];
    }

    public function everywhere(Request $request, Approvals $approvals, Product $product)
    {
        $d = $request->validate(['price' => 'required|numeric|between:0.01,99999999', 'places' => 'required|array|min:1|max:50', 'places.*' => 'integer|distinct']);

        return Everywhere::price($product, (float) $d['price'], array_map(intval(...), $d['places']), $this->context->tenant(), $approvals, $request->user()->id);
    }
}
