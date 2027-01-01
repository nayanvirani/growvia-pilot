<?php

namespace App\Growth;

use App\Agent\Agent;
use App\Approvals\Approvals;
use App\Catalog\Prices;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Task;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Plans an offer and says what it costs before anybody agrees to it. Plain arithmetic; no figure goes to an AI. */
class Promotions
{
    public const MOST = 30;

    public function __construct(private TenantContext $context, private Approvals $approvals) {}

    /** What the offer means. Works for a saved plan and for one somebody is still typing. */
    public function look(Promotion $p): array
    {
        $rules = Prices::rules($this->context->tenant());
        $products = Product::with('store:id,name,platform,mode,status')->whereKey($p->products)->orderBy('title')->get();
        $days = (int) $p->starts_on->diffInDays($p->ends_on) + 1;
        $sold = $this->sold($products);
        $ready = $this->context->tenant()->pricing !== null;
        $rows = [];
        foreach ($products as $x) {
            $old = (float) ($p->prices[$x->id] ?? $x->price);
            $new = $this->offer($old, $p->percent, $x);
            $known = $ready && $x->unit_cost !== null && $old > 0 && $x->currency === $rules['currency'];
            $keep = $known ? round(Prices::left($old, (float) $x->unit_cost, $rules), 2) : null;
            $left = $known ? round(Prices::left($new, (float) $x->unit_cost, $rules), 2) : null;
            $more = $keep > 0 && $left > 0 ? (int) ceil(round(100 * ($keep / $left - 1), 6)) : null;
            $usual = $sold[$x->id] * $days / 30;
            // Without the cost nobody knows how many more must be sold. Then the usual sales are the least.
            $need = (int) ceil($usual * (1 + ($more ?? 0) / 100));
            $rows[] = ['id' => $x->id, 'title' => $x->title, 'store' => $x->store->name, 'currency' => $x->currency, 'price' => $old, 'offer' => $new, 'keep' => $keep, 'left' => $left, 'more' => $more, 'stock' => $x->stock, 'need' => $need, 'goes' => Markets::takes($x->store, 'prices') && $x->variants <= 1, 'now' => (float) $x->price];
        }
        $loses = array_filter($rows, fn ($r) => $r['left'] !== null && $r['left'] <= 0);
        $short = array_filter($rows, fn ($r) => $r['stock'] !== null && $r['stock'] < $r['need']);
        $posts = ContentItem::whereIn('type', ['social_caption', 'pin', 'email'])->whereIn('product_id', $p->products)->whereNotIn('status', ['rejected'])->where(fn ($q) => $q->where('created_at', '>=', $p->created_at ?? now())->orWhereBetween('scheduled_at', [$p->starts_on->toDateString(), $p->ends_on->copy()->addDay()->toDateString()]))->count();
        $limit = Agent::rules($this->context->tenant())['limits']['price_change'];
        $missing = count(array_filter($rows, fn ($r) => $r['keep'] === null));

        return ['days' => $days, 'rows' => $rows, 'checks' => array_values(array_filter([
            ['key' => 'money', 'ok' => ! $loses && ! $missing, 'bad' => (bool) $loses, 'text' => match (true) {
                (bool) $loses => count($loses).' of '.count($rows).' products would lose money', ! $ready => 'Enter your fees to see what stays for you', $missing > 0 => "The cost of {$missing} products is missing", default => 'Money stays with every product'
            }, 'link' => $loses || ! $missing ? null : '/products/prices'],
            ['key' => 'limit', 'ok' => $p->percent <= $limit, 'bad' => false, 'text' => $p->percent <= $limit ? "Inside your limit of {$limit}% for price changes" : "More than your limit of {$limit}% for price changes", 'link' => $p->percent <= $limit ? null : '/agent/rules'],
            ['key' => 'stock', 'ok' => ! $short, 'bad' => false, 'text' => $short ? 'The stock of '.count($short).' products may not be enough' : 'The stock is enough, as far as it is known', 'link' => $short ? '/products/restock' : null],
            ['key' => 'posts', 'ok' => $posts > 0, 'bad' => false, 'text' => $posts ? "{$posts} posts or e-mails about these products" : 'No post about these products yet', 'link' => null],
        ]))];
    }

    /** Flipkart and buyers in India expect whole rupees. */
    private function offer(float $price, float $percent, Product $p): float
    {
        return round($price * (1 - $percent / 100), $p->currency === 'INR' && $price >= 20 ? 0 : 2);
    }

    /** Pieces in the last 30 days. @return array<int, int> */
    private function sold(Collection $products): array
    {
        $n = OrderItem::sold()->whereIn('orders.store_id', $products->pluck('store_id')->unique())->whereIn('product_ref', $products->pluck('external_id'))->where('placed_at', '>=', now()->subDays(30))->groupBy('orders.store_id', 'product_ref')->selectRaw('orders.store_id, product_ref, SUM(quantity) as n')->toBase()->get()->mapWithKeys(fn ($r) => ["{$r->store_id}:{$r->product_ref}" => (int) $r->n]);

        return $products->mapWithKeys(fn ($p) => [$p->id => $n["{$p->store_id}:{$p->external_id}"] ?? 0])->all();
    }

    /** Puts both days into the task list. Nothing changes in a shop yet. */
    public function plan(Promotion $p): void
    {
        if ($p->status !== 'draft') {
            throw new UserError('This offer is planned already.');
        }
        if ($p->ends_on->isPast() && ! $p->ends_on->isToday()) {
            throw new UserError('The last day has passed. Choose new days first.');
        }
        DB::transaction(function () use ($p) {
            foreach ([['Start', $p->starts_on->toDateString(), 'Ask for the offer prices on the page of the offer. Change those of your files by hand.'], ['End', $p->ends_on->copy()->addDay()->toDateString(), 'Ask for the old prices on the page of the offer. Change those of your files by hand.']] as [$what, $day, $text]) {
                Task::create(['type' => 'promotion', 'title' => mb_substr("{$what} the offer: {$p->name}", 0, 250), 'details' => $text, 'due_on' => $day, 'link' => "/campaigns/offers/{$p->id}"]);
            }
            $p->update(['status' => 'planned']);
        });
        Audit::log('promotion.planned', $p->name);
    }

    /** One request for each price that can be changed from here. Every one is approved or refused like any other price. */
    public function prices(Promotion $p, bool $start, int $user): array
    {
        $today = CarbonImmutable::now($this->context->tenant()->timezone)->toDateString();
        if ($start ? $p->status !== 'planned' : $p->status !== 'running') {
            throw new UserError($start ? 'Plan the offer first.' : 'The offer prices were not asked for yet.');
        }
        if ($start && ($today < $p->starts_on->toDateString() || $today > $p->ends_on->toDateString())) {
            throw new UserError('Ask for the offer prices between the first and the last day of the offer.');
        }
        $mine = Approval::where('action_type', 'change_price')->where('reason', $this->reason($p));
        if (! $start && $mine->clone()->whereIn('status', ['approved', 'executing'])->exists()) {
            throw new UserError('An offer price is on its way to your shop right now. Try again in a few minutes.');
        }
        $before = $p->prices ?? [];
        $asked = 0;
        $left = [];
        foreach (Product::with('store')->whereKey($p->products)->orderBy('id')->get() as $x) {
            $price = $start ? $this->offer((float) $x->price, $p->percent, $x) : (float) ($before[$x->id] ?? 0);
            // An offer price nobody has decided on yet must not arrive after the end.
            if (! $start) {
                $mine->clone()->whereIn('status', ['pending', 'waiting'])->where('payload->product_id', $x->id)->update(['status' => 'cancelled']);
            }
            if (! $start && ($price <= 0 || $price === (float) $x->price)) {
                continue; // It never got the offer price.
            }
            try {
                $this->approvals->price($x, $price, $user, $start ? $this->reason($p) : "End of the offer “{$p->name}”", back: ! $start);
                $before[$x->id] ??= (string) $x->price;
                $asked++;
            } catch (UserError $e) {
                $left[] = ['title' => $x->title, 'why' => $e->getMessage(), 'price' => $price, 'currency' => $x->currency];
            }
        }
        $p->update(['prices' => $before, 'status' => $start ? 'running' : 'ended']);
        Audit::log($start ? 'promotion.started' : 'promotion.ended', $p->name);

        return ['asked' => $asked, 'left' => $left];
    }

    private function reason(Promotion $p): string
    {
        return "Offer “{$p->name}” (number {$p->id})";
    }
}
