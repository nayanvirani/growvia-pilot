<?php

namespace App\Http\Controllers\Tenant;

use App\Catalog\ProductPages;
use App\Growth\AdChanges;
use App\Growth\Ads;
use App\Growth\Profit;
use App\Http\Controllers\Controller;
use App\Jobs\ReviewPages;
use App\Models\Product;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\Csv;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** What stays of the sales, what ads bring, and why visitors do not buy. */
class MoneyController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function profit(Profit $profit)
    {
        return $profit->month($this->context->tenant());
    }

    public function channels(Profit $profit)
    {
        return $profit->channels($this->context->tenant());
    }

    public function export(Profit $profit)
    {
        $p = $profit->month($this->context->tenant());
        abort_unless($p['ready'], 422, 'Some costs are missing, so there is no profit to export yet.');

        return Csv::download('profit.csv', ['item', 'amount', 'currency', 'percent_of_sales'], array_map(fn ($l) => [$l['name'], $l['amount'], $p['currency'], round(100 * $l['amount'] / $p['sales'], 1)], [...$p['lines'], ['name' => 'Profit', 'amount' => $p['profit']]]));
    }

    public function whatIf(Request $request, Profit $profit)
    {
        $f = $request->validate(['product' => 'nullable|integer', 'price' => 'nullable|numeric|between:0.01,99999999', 'cost' => 'nullable|numeric|between:0,99999999', 'units' => 'nullable|integer|between:0,1000000']);
        $number = fn (string $key) => isset($f[$key]) ? (float) $f[$key] : null;
        $product = isset($f['product']) ? Product::with('store:id,platform,mode')->findOrFail($f['product']) : null;

        return [
            'forecast' => $profit->forecast($this->context->tenant()),
            'plan' => $product ? $profit->whatIf($product, $this->context->tenant(), $number('price'), $number('cost'), isset($f['units']) ? (int) $f['units'] : null) + ['can_change' => Markets::takes($product->store, 'prices') && $product->variants <= 1] : null,
        ];
    }

    public function ads(Ads $ads)
    {
        return $ads->overview($this->context->tenant());
    }

    public function plan(Request $request, Ads $ads)
    {
        $data = $request->validate(['amount' => 'present|nullable|numeric|between:1,999999999', 'currency' => 'required|string|size:3|alpha:ascii|uppercase']);
        $tenant = $this->context->tenant();
        $tenant->update(['ads' => ['budget' => $data['amount'] === null ? null : ['amount' => (float) $data['amount'], 'currency' => $data['currency']]] + ($tenant->ads ?? [])]);
        Audit::log('ads.budget_planned');

        return $ads->overview($tenant);
    }

    /** Asks for the change. Somebody who may approve it does that under Approvals. */
    public function changeAd(Request $request, AdChanges $changes)
    {
        $d = $request->validate(['source' => 'required|in:meta_ads,google_ads', 'campaign' => 'required|string|regex:/^\d{1,25}$/D', 'what' => 'required|in:off,on,budget', 'budget' => 'required_if:what,budget|nullable|numeric|between:0.01,99999999']);

        return response()->json($changes->request($d['source'], $d['campaign'], $d['what'], isset($d['budget']) ? (float) $d['budget'] : null, $request->user()->id)->only(['id']), 201);
    }

    public function pages(Request $request, ProductPages $pages)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100']);

        return ['page' => $pages->list($f['search'] ?? null), 'due' => count($pages->due()), 'visits' => Product::whereNotNull('page_views')->exists()];
    }

    public function page(Product $product, ProductPages $pages)
    {
        return $pages->one($product);
    }

    public function review(Product $product, ProductPages $pages)
    {
        $pages->look($product);

        return $pages->one($product);
    }

    public function reviewMany()
    {
        ReviewPages::dispatch(0, $this->context->id());

        return response()->json(['started' => true], 202);
    }
}
