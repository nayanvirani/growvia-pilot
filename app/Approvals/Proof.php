<?php

namespace App\Approvals;

use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\CompetitorChange;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\ListingFigure;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Task;
use App\Support\Audit;
use App\Support\UserError;

/** Collects what the workspace knows about a request, for a reviewer who is not sure. Only saved figures: no AI writes here. */
class Proof
{
    public function collect(Approval $approval, ?string $question): Approval
    {
        if ($approval->status !== 'pending') {
            throw new UserError('This was already decided.');
        }
        $p = $approval->payload;
        $product = Product::with('store')->find($p['product_id'] ?? $approval->contentItem?->product_id);
        $facts = [
            ...($product ? $this->product($product, $approval) : []),
            ...($approval->action_type === 'change_ad' ? $this->ad($p) : []),
            ...(isset($p['lead_id']) && ($lead = Lead::with('sources')->find($p['lead_id'])) ? $this->lead($lead) : []),
            ...($approval->action_type === 'publish_channel' ? $this->posts($approval) : []),
        ];
        $approval->update(['proof' => $facts, 'asked_at' => now()] + ($question ? ['asked' => $question] : []));
        if ($question) {
            // What no figure can answer is a question for the person who asked, or for anybody in the team.
            Task::create(['type' => 'proof', 'user_id' => $approval->requested_by, 'title' => mb_substr("Answer a question about: {$approval->title}", 0, 250), 'details' => $question, 'link' => $approval->content_item_id ? "/studio/{$approval->content_item_id}" : '/approvals', 'due_on' => now()->addDay()]);
        }
        Audit::log('approval.proof_asked', $approval->title);

        return $approval;
    }

    private static function fact(string $name, string $text, string $source, ?string $link = null): array
    {
        return compact('name', 'text', 'source', 'link');
    }

    private function product(Product $p, Approval $approval): array
    {
        $shop = $p->store->name;
        $link = "/products/{$p->id}";
        $sold = fn (int $from, int $to) => (int) OrderItem::sold()->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id)->where('placed_at', '>=', now()->subDays($from))->where('placed_at', '<', now()->subDays($to))->sum('quantity');
        $facts = [
            self::fact('Sold', "{$sold(30, 0)} in the last 30 days, {$sold(60, 30)} in the 30 days before", "Orders of {$shop}", $link),
            self::fact('Listing score', "{$p->score} of 100", 'Counted from title, text, photos and details', $link),
        ];
        if ($p->stock !== null) {
            $facts[] = self::fact('In stock', (string) $p->stock, $shop, $link);
        }
        $seen = ListingFigure::where('store_id', $p->store_id)->where('kind', 'product')->whereIn('name', array_filter([$p->external_id, $p->sku]))->orderByDesc('to')->first();
        if ($seen) {
            $facts[] = self::fact('Seen by buyers', implode(', ', array_filter([$seen->shown !== null ? number_format($seen->shown).' times shown' : null, $seen->opened !== null ? number_format($seen->opened).' times opened' : null, $seen->bought !== null ? number_format($seen->bought).' bought' : null])), 'Your uploaded report', '/research/visible');
        }
        $before = Approval::whereKeyNot($approval->id)->where('status', 'executed')->whereIn('action_type', ['publish_product', 'change_price'])->where('payload->product_id', $p->id)->latest('executed_at')->limit(3)->get(['title', 'executed_at', 'undone_at']);
        foreach ($before as $a) {
            $facts[] = self::fact('Changed before', $a->title.($a->undone_at ? ' (undone later)' : ''), $a->executed_at?->format('j M Y') ?? 'Earlier', '/approvals?show=history');
        }
        foreach ($approval->action_type === 'change_price' ? CompetitorChange::with('competitor:id,name')->where('kind', 'price')->latest('id')->limit(3)->get() : [] as $c) {
            $facts[] = self::fact('Price elsewhere', $c->title.($c->compare ? ". {$c->compare}" : ''), "{$c->competitor->name}, {$c->created_at->format('j M Y')}", $c->url ?: '/research/shops');
        }

        return $facts;
    }

    private function ad(array $p): array
    {
        $row = CampaignMetric::where('source', $p['source'] ?? '')->where('campaign_name', $p['name'] ?? '')->latest('id')->first();
        if (! $row) {
            return [];
        }
        $f = $row->figures;
        $money = fn ($v) => trim(($f['currency'] ?? '').' '.number_format((float) $v, 2));

        return array_values(array_filter([
            self::fact('Spent in 30 days', $money($f['spend'] ?? 0), 'Your ad account', '/campaigns/ads'),
            isset($f['sales']) ? self::fact('Sales from this campaign', $money($f['sales']), 'Your ad account, as it counts them', '/campaigns/ads') : null,
            isset($f['clicks']) ? self::fact('Clicks', number_format((float) $f['clicks']), 'Your ad account', '/campaigns/ads') : null,
            isset($f['week_spend']) ? self::fact('Spent in the last 7 days', $money($f['week_spend']), 'Your ad account', '/campaigns/ads') : null,
        ]));
    }

    private function lead(Lead $lead): array
    {
        $facts = [self::fact('Fit', "{$lead->fit_score} of 100", 'Counted from the points on the company page', "/leads/{$lead->id}")];
        foreach ($lead->sources->take(4) as $s) {
            $facts[] = self::fact('Where it was found', mb_substr(($s->evidence['description'] ?? '') ?: ($s->evidence['title'] ?? '') ?: $lead->company, 0, 200), $s->collected_at?->format('j M Y') ?? 'Saved source', $s->source_url);
        }

        return $facts;
    }

    private function posts(Approval $approval): array
    {
        $item = $approval->contentItem;
        if (! $item) {
            return [];
        }
        $same = ContentItem::whereKeyNot($item->id)->where('type', $item->type)->where('status', 'published');
        $facts = [self::fact('Published before', (clone $same)->where('published_at', '>=', now()->subDays(30))->count().' of this kind in the last 30 days', 'Your studio', '/studio')];
        if ($item->product_id && $last = (clone $same)->where('product_id', $item->product_id)->latest('published_at')->first()) {
            $facts[] = self::fact('Same product', "{$last->title}, {$last->published_at?->format('j M Y')}", 'Your studio', "/studio/{$last->id}");
        }

        return $facts;
    }
}
