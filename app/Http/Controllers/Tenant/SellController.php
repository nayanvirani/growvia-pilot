<?php

namespace App\Http\Controllers\Tenant;

use App\Growth\Promotions;
use App\Growth\Returns;
use App\Growth\Reviews;
use App\Growth\Sending;
use App\Growth\Visibility;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Review;
use App\Support\Csv;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Selling on marketplaces: being seen, reviews, returns and offers. */
class SellController extends Controller
{
    public function visibility(Request $request, Visibility $visibility)
    {
        return $visibility->overview($request->validate(['store' => 'nullable|integer'])['store'] ?? null);
    }

    /* ---------- reviews ---------- */

    public function reviews(Request $request, Reviews $reviews)
    {
        $f = $request->validate(['store' => 'nullable|integer', 'show' => 'nullable|in:open,all', 'topic' => 'nullable|string|max:20']);
        $q = Review::with('store:id,name')->when($f['store'] ?? null, fn ($q, $v) => $q->where('store_id', $v))->when($f['topic'] ?? null, fn ($q, $v) => $q->whereJsonContains('topics', $v))
            ->when(($f['show'] ?? 'open') === 'open' && empty($f['topic']), fn ($q) => $reviews->open($q));

        return $reviews->overview($f['store'] ?? null) + ['page' => $q->latest('written_on')->latest('id')->paginate(15, ['id', 'store_id', 'title', 'stars', 'text', 'topics', 'answer', 'answered_at', 'written_on'])];
    }

    public function sortReviews(Reviews $reviews)
    {
        return ['sorted' => $reviews->sortByAi()];
    }

    public function answerReview(Review $review, Reviews $reviews)
    {
        return $reviews->answer($review)->only(['id', 'answer']);
    }

    public function saveReview(Request $request, Review $review)
    {
        $data = $request->validate(['answer' => 'sometimes|nullable|string|max:3000', 'answered' => 'sometimes|boolean']);
        $review->update(array_diff_key($data, ['answered' => 1]) + (isset($data['answered']) ? ['answered_at' => $data['answered'] ? now() : null] : []));

        return $review->only(['id', 'answer', 'answered_at']);
    }

    /* ---------- stock and returns ---------- */

    public function returns(Returns $returns)
    {
        return $returns->overview();
    }

    public function exportReturns(Returns $returns)
    {
        return Csv::download('returns.csv', ['product', 'shop', 'sold_90_days', 'returned_90_days', 'returned_percent'], array_map(fn ($r) => [$r['title'], $r['store'], $r['sold'], $r['back'], $r['rate']], $returns->products()));
    }

    public function sending(Sending $sending)
    {
        return $sending->overview();
    }

    /** How fast the shop promises to send, for orders without a day of their own. */
    public function saveSending(Request $request, Sending $sending, TenantContext $context)
    {
        $context->tenant()->update($request->validate(['send_days' => 'present|nullable|integer|min:1|max:60']));

        return $sending->overview();
    }

    /* ---------- offers ---------- */

    public function offers()
    {
        return Promotion::latest('starts_on')->latest('id')->limit(100)->get()->map(fn ($p) => $p->only(['id', 'name', 'percent', 'starts_on', 'ends_on', 'status']) + ['products' => count($p->products)]);
    }

    private function input(Request $request): array
    {
        $d = $request->validate([
            'name' => 'required|string|max:120', 'products' => 'required|array|min:1|max:'.Promotions::MOST, 'products.*' => 'integer|distinct', 'percent' => 'required|numeric|between:1,90',
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on', 'ads' => 'nullable|numeric|between:0,999999999',
        ]);
        if (date_create($d['starts_on'])->diff(date_create($d['ends_on']))->days > 90) {
            throw new UserError('An offer can last 90 days at most.');
        }
        // Products of another workspace are not found, so they drop out here.
        $d['products'] = Product::whereKey($d['products'])->pluck('id')->all();
        abort_unless($d['products'], 404);

        return $d;
    }

    public function saveOffer(Request $request, ?Promotion $offer = null)
    {
        if ($offer?->exists && $offer->status !== 'draft') {
            throw new UserError('This offer is planned already. Make a new one.');
        }
        $offer = $offer?->exists ? tap($offer)->update($this->input($request)) : Promotion::create($this->input($request));

        return response()->json($offer->only(['id']), 201);
    }

    public function offer(Promotion $offer, Promotions $promotions, TenantContext $context)
    {
        return $offer->only(['id', 'name', 'products', 'percent', 'starts_on', 'ends_on', 'ads', 'status']) + ['today' => now($context->tenant()->timezone)->toDateString(), 'look' => $promotions->look($offer)];
    }

    public function planOffer(Promotion $offer, Promotions $promotions)
    {
        $promotions->plan($offer);

        return response()->noContent();
    }

    public function offerPrices(Request $request, Promotion $offer, Promotions $promotions)
    {
        return $promotions->prices($offer, $request->validate(['start' => 'required|boolean'])['start'], $request->user()->id);
    }

    public function deleteOffer(Promotion $offer)
    {
        if ($offer->status === 'running') {
            throw new UserError('Ask for the old prices first. Then you can delete this offer.');
        }
        $offer->delete();

        return response()->noContent();
    }
}
