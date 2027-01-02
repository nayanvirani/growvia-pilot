<?php

namespace App\Http\Controllers\Tenant;

use App\Approvals\Approvals;
use App\Catalog\Matches;
use App\Catalog\Prices;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Checks prices against cost and fees. A new price goes to approval first. */
class PriceController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function index(Request $request)
    {
        $f = $request->validate(['show' => 'nullable|in:low,unknown', 'search' => 'nullable|string|max:100']);
        $rules = Prices::rules($this->context->tenant());
        $list = Prices::list($rules);
        $sum = (clone $list)->reorder()->selectRaw('COUNT(*) as n, SUM(CASE WHEN margin < 0 THEN 1 ELSE 0 END) as loss, SUM(CASE WHEN margin < ? THEN 1 ELSE 0 END) as low, SUM(CASE WHEN margin IS NULL THEN 1 ELSE 0 END) as missing', [$rules['margin']])->toBase()->first();

        return [
            'ready' => $this->context->tenant()->pricing !== null, 'rules' => $rules, 'count' => array_map('intval', (array) $sum),
            'page' => $list->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('title', "%{$v}%")->orWhereLike('sku', "%{$v}%")))
                ->when($f['show'] ?? null, fn ($q, $v) => $v === 'low' ? $q->where('margin', '<', $rules['margin']) : $q->whereNull('margin'))
                ->paginate(25)->through(fn ($p) => $p->only(['id', 'title', 'sku', 'price', 'currency', 'unit_cost']) + ['check' => Prices::check($p, $rules)]),
        ];
    }

    public function rules(Request $request)
    {
        $data = $request->validate([
            'currency' => 'required|string|size:3|alpha:ascii|uppercase', 'tax' => 'required|numeric|between:0,100', 'fee_percent' => 'required|numeric|between:0,90',
            'fee_fixed' => 'required|numeric|between:0,9999999', 'shipping' => 'required|numeric|between:0,9999999', 'margin' => 'required|numeric|between:0,90',
        ]);
        $this->context->tenant()->update(['pricing' => ['currency' => $data['currency']] + array_map(fn ($v) => $v + 0, array_diff_key($data, ['currency' => 1]))]);
        Audit::log('prices.rules_changed');

        return response()->noContent();
    }

    public function change(Request $request, Approvals $approvals, Product $product)
    {
        $data = $request->validate(['price' => 'required|numeric|between:0.01,99999999', 'variant' => 'nullable|string|max:190']);

        return response()->json($approvals->price($product, (float) $data['price'], $request->user()->id, variant: $data['variant'] ?? null)->only(['id']), 201);
    }

    public function costs(Request $request)
    {
        $data = $request->validate(['costs' => 'required|array|min:1|max:100', 'costs.*.id' => 'required|integer|distinct', 'costs.*.cost' => 'present|nullable|numeric|between:0,99999999']);
        DB::transaction(function () use ($data) {
            foreach ($data['costs'] as $c) {
                // Without touching updated_at: that is when the shop's copy was read.
                Product::whereKey($c['id'])->toBase()->update(['unit_cost' => $c['cost']]);
            }
            Matches::spreadCost(array_column($data['costs'], 'id'));
        });
        Audit::log('prices.costs_changed', null, ['products' => count($data['costs'])]);

        return response()->noContent();
    }
}
