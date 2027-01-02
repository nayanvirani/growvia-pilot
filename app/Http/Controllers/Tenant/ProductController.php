<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Agent;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Catalog\Catalog;
use App\Catalog\Facts;
use App\Catalog\Keywords;
use App\Catalog\Prices;
use App\Catalog\Stock;
use App\Growth\Connected;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Store;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\Tags;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'store' => 'nullable|integer', 'score' => 'nullable|in:weak,fair,good', 'low_stock' => 'nullable|boolean', 'collection' => 'nullable|string|max:255', 'tag' => 'nullable|string|max:'.Tags::LONG]);

        return [
            'stores' => Store::has('products')->get(['id', 'name']),
            'collections' => Product::whereNotNull('collections')->limit(2000)->pluck('collections')->flatten()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->take(200)->values(),
            'tags' => Tags::used(Product::class),
            'page' => Product::with('store:id,name,platform')
                ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('title', "%{$v}%")->orWhereLike('sku', "%{$v}%")))
                ->when($f['store'] ?? null, fn ($q, $v) => $q->where('store_id', $v))
                ->when($f['score'] ?? null, fn ($q, $v) => $q->whereBetween('score', ['weak' => [0, 49], 'fair' => [50, 79], 'good' => [80, 100]][$v]))
                ->when($f['collection'] ?? null, fn ($q, $v) => $q->whereJsonContains('collections', $v))
                ->when($f['tag'] ?? null, fn ($q, $v) => $q->whereJsonContains('tags', $v))
                ->when($f['low_stock'] ?? false, fn ($q) => $q->where('stock', '<=', config('growvia.low_stock_threshold')))
                ->orderBy('score')->orderBy('id')->paginate(25, ['id', 'store_id', 'title', 'sku', 'price', 'currency', 'stock', 'score', 'images', 'tags']),
            'low_stock' => (int) config('growvia.low_stock_threshold'),
        ];
    }

    /** What is in stock and nobody buys. */
    public function still()
    {
        $page = Stock::standingStill()->simplePaginate(50);
        Stock::lastSold($page->getCollection());

        return ['days' => Stock::STILL, 'page' => $page];
    }

    /** What to order again soon, at the speed it sells now. */
    public function restock()
    {
        return ['soon' => Stock::SOON, 'enough' => Stock::ENOUGH, 'products' => array_map(fn ($p) => array_diff_key($p, ['warned_at' => 1]), array_slice(Stock::runningOut(), 0, 100))];
    }

    public function show(Product $product, TenantContext $context)
    {
        return $product->load('store:id,name,platform,status,mode')->toArray() + [
            'price_goes' => Markets::takes($product->store, 'prices'), 'variant_prices' => Markets::takes($product->store, 'prices') && Approvals::variantPrices($product),
            'checks' => Catalog::score($product)['checks'],
            'missing_words' => Keywords::missing($product),
            'prices' => ['ready' => $context->tenant()->pricing !== null, 'rules' => $rules = Prices::rules($context->tenant()), 'check' => Prices::check($product, $rules)],
            'drafts' => ContentItem::where('product_id', $product->id)->latest('id')->limit(10)->get(['id', 'type', 'title', 'status', 'meta', 'created_at']),
            'last_change' => Approval::with('reviewer:id,name')->where('action_type', 'publish_product')->where('status', 'executed')->whereNull('undone_at')->where('payload->product_id', $product->id)->latest('executed_at')->latest('id')->first()?->only(['id', 'executed_at', 'can_undo', 'reviewer']),
        ];
    }

    public function connected(Product $product, TenantContext $context)
    {
        return Connected::show($context->tenant(), $product);
    }

    public function tags(Request $request, Product $product, TenantContext $context)
    {
        $product->update(['tags' => Tags::clean($request->validate(Tags::RULES)['tags'])]);

        return $this->show($product, $context);
    }

    /** What the AI may say about a product, and what it must not. */
    public function facts(Request $request, Product $product)
    {
        $data = $request->validate(['facts' => 'present|array|max:40', 'facts.*' => 'string|max:300', 'not_true' => 'present|array|max:40', 'not_true.*' => 'string|max:300']);
        Facts::save($product, $data['facts'], Facts::without($data['not_true'], $data['facts']));
        Audit::log('product.facts_changed', $product->title);

        return $product->only(['facts', 'not_true']);
    }

    /** Writes a better listing and puts it up for approval. */
    public function improve(Request $request, Product $product, Writer $writer, Approvals $approvals)
    {
        $item = $writer->listing($product);
        $approvals->request($item, $request->user()->id);

        return response()->json($item->only(['id']), 201);
    }

    /** Several at once: the agent writes them one after the other in the background. */
    public function improveMany(Request $request, Agent $agent)
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:25', 'ids.*' => 'integer|distinct']);
        $ids = Product::whereIn('id', $data['ids'])->orderBy('score')->pluck('id')->all();
        abort_unless($ids, 404, 'These products no longer exist.');

        return response()->json($agent->improve($ids)->only(['id']), 201);
    }

    public function export()
    {
        $columns = ['sku', 'title', 'description', 'meta_title', 'meta_description', 'price', 'currency', 'stock', 'url', 'score'];

        return Csv::download('products.csv', $columns, Product::orderBy('id')->lazy()->map(fn ($p) => array_map(fn ($c) => $p->{$c}, $columns)));
    }
}
