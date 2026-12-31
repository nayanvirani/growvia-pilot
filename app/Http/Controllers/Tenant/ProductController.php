<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Catalog\Catalog;
use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Store;
use App\Support\Csv;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['search' => 'nullable|string|max:100', 'store' => 'nullable|integer', 'score' => 'nullable|in:weak,fair,good', 'low_stock' => 'nullable|boolean']);

        return [
            'stores' => Store::has('products')->get(['id', 'name']),
            'page' => Product::with('store:id,name,platform')
                ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('title', "%{$v}%")->orWhereLike('sku', "%{$v}%")))
                ->when($f['store'] ?? null, fn ($q, $v) => $q->where('store_id', $v))
                ->when($f['score'] ?? null, fn ($q, $v) => $q->whereBetween('score', ['weak' => [0, 49], 'fair' => [50, 79], 'good' => [80, 100]][$v]))
                ->when($f['low_stock'] ?? false, fn ($q) => $q->where('stock', '<=', config('growvia.low_stock_threshold')))
                ->orderBy('score')->orderBy('id')->paginate(25, ['id', 'store_id', 'title', 'sku', 'price', 'currency', 'stock', 'score', 'images']),
            'low_stock' => (int) config('growvia.low_stock_threshold'),
        ];
    }

    public function show(Product $product)
    {
        return $product->load('store:id,name,platform,status')->toArray() + [
            'checks' => Catalog::score($product)['checks'],
            'drafts' => ContentItem::where('product_id', $product->id)->latest('id')->limit(10)->get(['id', 'type', 'title', 'status', 'meta', 'created_at']),
        ];
    }

    /** Writes a better listing and puts it up for approval. */
    public function improve(Request $request, Product $product, Writer $writer, Approvals $approvals)
    {
        $item = $writer->listing($product);
        $approvals->request($item, $request->user()->id);

        return response()->json($item->only(['id']), 201);
    }

    public function export()
    {
        $columns = ['sku', 'title', 'description', 'meta_title', 'meta_description', 'price', 'currency', 'stock', 'url', 'score'];

        return Csv::download('products.csv', $columns, Product::orderBy('id')->lazy()->map(fn ($p) => array_map(fn ($c) => $p->{$c}, $columns)));
    }
}
