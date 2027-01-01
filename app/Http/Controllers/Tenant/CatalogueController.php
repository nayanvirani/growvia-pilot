<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Agent;
use App\Ai\Prompts;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Catalog\BulkChange;
use App\Catalog\MarketTexts;
use App\Catalog\Matches;
use App\Catalog\Prices;
use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Store;
use App\Support\Audit;
use App\Support\Csv;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** One catalogue: every product once, with each place where it is for sale. */
class CatalogueController extends Controller
{
    public function index(Request $request, TenantContext $context)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'store' => 'nullable|integer', 'show' => 'nullable|in:weak,low,one']);
        // A filter looks at every place, and the product is shown once with all of them.
        $any = fn ($q, $where) => $q->where(fn ($w) => $w->where($where)->orWhereIn('products.id', Product::whereNotNull('same_as')->where($where)->select('same_as')));
        $page = Matches::once(Product::query())->where('status', 'active')
            ->when($f['search'] ?? null, fn ($q, $v) => $any($q, fn ($w) => $w->where(fn ($x) => $x->whereLike('title', "%{$v}%")->orWhereLike('sku', "%{$v}%"))))
            ->when($f['store'] ?? null, fn ($q, $v) => $any($q, fn ($w) => $w->where('store_id', $v)))
            ->when(($f['show'] ?? '') === 'weak', fn ($q) => $any($q, fn ($w) => $w->where('score', '<', 50)))
            ->when(($f['show'] ?? '') === 'low', fn ($q) => $any($q, fn ($w) => $w->where('stock', '<=', config('growvia.low_stock_threshold'))))
            ->when(($f['show'] ?? '') === 'one', fn ($q) => $q->whereNotIn('products.id', Product::whereNotNull('same_as')->select('same_as')))
            ->orderBy('title')->orderBy('id')->paginate(25, ['id', 'store_id', 'title', 'sku', 'price', 'currency', 'stock', 'score', 'images', 'unit_cost', 'same_as']);
        $others = Product::whereIn('same_as', $page->pluck('id'))->get(['id', 'store_id', 'title', 'stock', 'score', 'same_as'])->groupBy('same_as');
        $stores = Store::get(['id', 'name', 'mode', 'status'])->keyBy('id');
        $rules = Prices::rules($context->tenant());
        $ready = $context->tenant()->pricing !== null;

        return [
            'stores' => $stores->where('status', 'connected')->values()->map->only(['id', 'name']),
            'markets' => MarketTexts::markets(),
            'unmatched' => $stores->where('status', 'connected')->count() > 1 ? count(Matches::suggest()) : 0,
            'page' => $page->through(fn ($p) => $p->only(['id', 'title', 'sku', 'stock']) + [
                'image' => $p->images[0] ?? null, 'margin' => $ready ? Prices::check($p, $rules)['margin'] ?? null : null,
                'places' => collect([$p])->concat($others[$p->id] ?? [])->map(fn ($x) => ['id' => $x->id, 'store' => $stores[$x->store_id]->name, 'score' => $x->score, 'stock' => $x->stock])->all(),
            ]),
        ];
    }

    /** Where one product is for sale, its set and its texts per marketplace. */
    public function show(Product $product)
    {
        $group = Matches::of($product)->with('store:id,name,platform,mode')->orderBy('id')->get(['id', 'store_id', 'title', 'sku', 'price', 'currency', 'stock', 'score', 'same_as']);
        $texts = ContentItem::whereIn('product_id', $group->pluck('id'))->where('type', 'market_listing')->latest('id')->get()->unique('channel');

        return [
            'places' => $group->map(fn ($p) => $p->only(['id', 'title', 'sku', 'price', 'currency', 'stock', 'score']) + ['store' => $p->store->name]),
            'set' => Matches::set($product),
            'markets' => collect(MarketTexts::markets())->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'used' => $group->contains(fn ($p) => $p->store->platform === $key),
                'text' => ($t = $texts->firstWhere('channel', $key)) ? $t->only(['id', 'status']) + ['score' => MarketTexts::check($key, $product, MarketTexts::ofItem($t))['score']] : null])->sortByDesc(fn ($m) => [$m['text'] !== null, $m['used']])->values(),
        ];
    }

    public function suggestions()
    {
        return ['pairs' => Matches::suggest()];
    }

    public function match(Request $request)
    {
        $pairs = $request->validate(['pairs' => 'required|array|min:1|max:100', 'pairs.*' => 'array|size:2', 'pairs.*.*' => 'integer'])['pairs'];
        foreach ($pairs as [$a, $b]) {
            Matches::join(Product::findOrFail($a), Product::findOrFail($b));
        }
        Audit::log('products.matched', null, ['pairs' => count($pairs)]);

        return ['matched' => count($pairs)];
    }

    public function separate(Product $product)
    {
        Matches::part($product);
        Audit::log('products.separated', $product->title);

        return response()->noContent();
    }

    public function set(Request $request, Product $product)
    {
        $parts = $request->validate(['parts' => 'present|array|max:20', 'parts.*.id' => 'required|integer', 'parts.*.quantity' => 'required|integer|between:1,999'])['parts'];
        Matches::saveSet($product, $parts);
        Audit::log('products.set_changed', $product->title);

        return ['set' => Matches::set($product)];
    }

    public function write(Request $request, Product $product, Writer $writer)
    {
        $data = $request->validate(['market' => ['required', Rule::in(array_keys(MarketTexts::markets()))], 'language' => ['nullable', Rule::in(Prompts::LANGUAGES)]]);

        return response()->json($writer->market($product, $data['market'], $data['language'] ?? null)->only(['id']), 201);
    }

    /** Several products for one marketplace, written in the background. */
    public function writeMany(Request $request, Agent $agent)
    {
        $data = $request->validate(['market' => ['required', Rule::in(array_keys(MarketTexts::markets()))], 'ids' => 'required|array|min:1|max:25', 'ids.*' => 'integer|distinct']);
        $ids = Product::whereIn('id', $data['ids'])->pluck('id')->all();
        abort_unless($ids, 404, 'These products no longer exist.');

        return response()->json($agent->markets($ids, $data['market'])->only(['id']), 201);
    }

    /** Approved texts as a file for the seller pages. */
    public function export(Request $request)
    {
        $market = $request->validate(['market' => ['required', Rule::in(array_keys(MarketTexts::markets()))]])['market'];

        return Csv::download("{$market}-listings.csv", MarketTexts::header($market), MarketTexts::rows($market));
    }

    public function preview(Request $request, BulkChange $bulk)
    {
        return $bulk->preview($this->change($request));
    }

    public function apply(Request $request, BulkChange $bulk, Approvals $approvals)
    {
        $ids = $request->validate(['include' => 'required|array|min:1|max:'.BulkChange::MOST, 'include.*' => 'integer|distinct'])['include'];

        return response()->json($bulk->request($this->change($request), $ids, $approvals, $request->user()->id), 201);
    }

    public function exportChanges(BulkChange $bulk)
    {
        return Csv::download('changed-listings.csv', ['channel', 'sku', 'title', 'description'], $bulk->rows());
    }

    private function change(Request $request): array
    {
        return $request->validate([
            'what' => 'required|in:size,replace,end', 'find' => 'required_if:what,replace|nullable|string|max:100', 'text' => 'nullable|string|max:100', 'products' => 'required|in:weak,all,chosen',
            'ids' => 'required_if:products,chosen|array|max:'.BulkChange::MOST, 'ids.*' => 'integer', 'stores' => 'array|max:50', 'stores.*' => 'integer',
        ]);
    }
}
