<?php

namespace App\Http\Controllers\Tenant;

use App\Campaigns\SplitTests;
use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\SplitTest;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

class SplitTestController extends Controller
{
    public function __construct(private SplitTests $tests, private TenantContext $context) {}

    public function index()
    {
        return [
            'tests' => SplitTest::with('product:id,title')->latest('id')->limit(100)->get()->map(fn ($t) => $t->only(['id', 'what', 'old', 'new', 'status', 'started_at', 'ended_at', 'kept']) + ['product' => $t->product->title, 'verdict' => $t->result['verdict'] ?? null]),
            'shops' => Store::whereIn('platform', SplitTests::PLATFORMS)->where('status', 'connected')->get(['id', 'name', 'platform']),
            'script' => url('/t/'.$this->tests->key().'.js'), 'seen_at' => $this->context->tenant()->script_seen_at,
        ];
    }

    /** The page now, and the newest title the agent wrote for it. */
    public function product(Product $product)
    {
        $draft = ContentItem::where('product_id', $product->id)->where('type', 'listing')->where('title', '!=', $product->title)->whereIn('status', ['draft', 'review', 'approved'])->latest('id')->value('title');

        return $product->only(['id', 'title']) + ['idea' => $draft ? mb_substr($draft, 0, 200) : null];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['product_id' => 'required|integer', 'what' => 'required|in:title,note', 'new' => 'required|string|min:3|max:200']);

        return response()->json(['id' => $this->tests->create(Product::with('store')->findOrFail($data['product_id']), $data['what'], $data['new'])->id], 201);
    }

    public function show(SplitTest $test)
    {
        $test->load('product:id,title,url,store_id,external_id,currency');
        $now = $test->status === 'running' ? $this->tests->figures($test) : $test->result;
        $days = $test->started_at ? max(1, $test->started_at->diffInDays($test->ended_at ?? now())) : null;
        $people = $now ? $now['old']['visitors'] + $now['new']['visitors'] : 0;

        return $test->only(['id', 'what', 'old', 'new', 'status', 'needed', 'started_at', 'ended_at', 'ended_by', 'missed_at', 'kept']) + [
            'product' => $test->product->only(['id', 'title', 'url']), 'figures' => $now, 'visitors' => $people,
            'days_left' => $test->status === 'running' && $people >= 20 && $people < $test->needed ? (int) ceil(($test->needed - $people) / ($people / $days)) : null,
            'longest' => SplitTests::LONGEST, 'installed' => $this->context->tenant()->script_seen_at !== null,
            'preview' => $test->product->url.(str_contains((string) $test->product->url, '?') ? '&' : '?').'cp_preview='.SplitTests::preview($test),
        ];
    }

    public function start(SplitTest $test)
    {
        $this->tests->start($test->load('product.store'));

        return $this->show($test->refresh());
    }

    public function end(Request $request, SplitTest $test)
    {
        $this->tests->end($test->load('product'), $request->validate(['keep' => 'required|in:old,new'])['keep']);

        return $this->show($test->refresh());
    }

    public function destroy(SplitTest $test)
    {
        $this->tests->remove($test);

        return response()->noContent();
    }
}
