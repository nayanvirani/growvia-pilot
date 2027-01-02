<?php

namespace App\Reports;

use App\Catalog\Prices;
use App\Growth\Cash;
use App\Models\ChannelAccount;
use App\Models\Document;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;

/** What may go wrong later, early enough to do something. Counted with the limits of the owner. */
class Risks
{
    /** One channel, product or supplier above this share is a risk. */
    public const SHARE = 40;

    /** @param bool $money Whether this person may see the bank account. @return list<array{title: string, text: string, when: string, size: string, link: string, action: string}> The worst first */
    public static function find(Tenant $tenant, bool $money = true): array
    {
        $share = $tenant->outlook['share'] ?? self::SHARE;
        $forecast = Forecast::shop($tenant);
        $list = [...self::stock($tenant), ...self::onOne($share), ...self::margins($tenant), ...self::money($tenant, $forecast, $money), ...self::access()];
        $goal = $tenant->goals['sales'] ?? null;
        if ($goal && $forecast['high'] !== null && ($tenant->goals['currency'] ?? null) === $forecast['currency'] && $forecast['high'] < $goal) {
            $list[] = ['title' => 'Your sales target may be missed', 'text' => "{$forecast['currency']} ".number_format($goal).' is your target. At most about '.number_format($forecast['high']).' is likely in 30 days.', 'when' => 'In 30 days', 'size' => 'medium', 'link' => '/forecast', 'action' => 'See the forecast'];
        }
        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($list, fn ($a, $b) => $rank[$a['size']] <=> $rank[$b['size']]);

        return $list;
    }

    private static function stock(Tenant $tenant): array
    {
        ['items' => $items, 'lead' => $lead] = Forecast::products($tenant);
        $short = array_filter($items, fn ($p) => $p['soon'] !== null && $p['soon'] <= $lead && $p['stage'] !== 'ending');
        usort($short, fn ($a, $b) => [$a['soon'], -$a['likely']] <=> [$b['soon'], -$b['likely']]);

        return array_map(fn ($p) => [
            'title' => $p['stock'] ? "“{$p['title']}” may sell out before new pieces arrive" : "“{$p['title']}” is sold out",
            'text' => $p['stock'] ? "{$p['stock']} left, {$p['low']} to {$p['high']} may sell in 30 days. New pieces need {$lead} days." : "{$p['low']} to {$p['high']} could sell in 30 days. New pieces need {$lead} days.",
            'when' => $p['stock'] ? "In {$p['soon']}".($p['late'] !== null && $p['late'] !== $p['soon'] ? " to {$p['late']}" : '').' days' : 'Now', 'size' => 'high', 'link' => "/decisions/new?product={$p['id']}&about=stock", 'action' => 'Compare options',
        ], array_slice($short, 0, 5));
    }

    private static function onOne(float $share): array
    {
        $list = [];
        $sum = fn ($q) => $q->where('placed_at', '>=', now()->subDays(90));
        $orders = $sum(Order::whereNotIn('status', Order::LOST))->groupBy('store_id', 'currency')->selectRaw('store_id, currency, SUM(total) as total, COUNT(*) as n')->toBase()->get();
        $currency = $orders->groupBy('currency')->sortByDesc(fn ($g) => $g->sum('n'))->keys()->first();
        $orders = $orders->where('currency', $currency);
        $all = $orders->sum('total');
        if ($orders->sum('n') < 20 || $all <= 0) {
            return [];
        }
        $top = $orders->sortByDesc('total')->first();
        $percent = (int) round(100 * $top->total / $all);
        $name = Store::find($top->store_id)?->name ?? 'one shop';
        if ($percent > $share) {
            $list[] = ['title' => $percent === 100 ? "All your sales come from {$name}" : "Very much depends on {$name}", 'text' => "{$percent} of 100 come from there, in 90 days. If it stops or changes its rules, they are gone.", 'when' => 'At any time', 'size' => 'medium', 'link' => '/connect', 'action' => 'Add a channel'];
        }
        $best = Sales::best(now()->subDays(90)->toImmutable(), now()->toImmutable(), null, null);
        $best = array_values(array_filter($best, fn ($b) => ($b['currency'] ?? $currency) === $currency));
        usort($best, fn ($a, $b) => $b['total'] <=> $a['total']);
        if ($best && count($best) > 1 && 100 * $best[0]['total'] / $all > $share) {
            $list[] = ['title' => "Very much depends on “{$best[0]['title']}”", 'text' => round(100 * $best[0]['total'] / $all).' of 100 of your sales are this product.', 'when' => 'At any time', 'size' => 'medium', 'link' => '/new-products', 'action' => 'See new products'];
        }
        $paid = Document::where('kind', 'invoice')->where('status', 'used')->where('created_at', '>=', now()->subYear())->whereNotNull('supplier')->whereNotNull('total')->groupBy('supplier', 'currency')->selectRaw('supplier, currency, SUM(total) as total, COUNT(*) as n')->toBase()->get();
        $paid = $paid->groupBy('currency')->sortByDesc(fn ($g) => $g->sum('n'))->first();
        if ($paid && $paid->sum('n') >= 3 && $paid->count() > 1 && 100 * $paid->max('total') / $paid->sum('total') > $share) {
            $big = $paid->sortByDesc('total')->first();
            $list[] = ['title' => 'Very much depends on one supplier', 'text' => round(100 * $big->total / $paid->sum('total'))." of 100 of what you buy comes from {$big->supplier}.", 'when' => 'At any time', 'size' => 'medium', 'link' => '/documents', 'action' => 'See the invoices'];
        }

        return $list;
    }

    private static function margins(Tenant $tenant): array
    {
        $r = Prices::rules($tenant);
        if ($tenant->pricing === null) {
            return [];
        }
        $weak = Product::fromSub(Prices::list($r)->limit(200), 'products')->whereNotNull('margin')->where('margin', '<', $r['margin'])->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0))->orderBy('margin')->limit(3)->get();

        return $weak->map(fn ($p) => ['title' => $p->margin < 0 ? "You lose money with each “{$p->title}”" : "Little stays of “{$p->title}”", 'text' => round($p->margin).' of 100 stay after cost and fees. Your limit is '.round($r['margin']).'.', 'when' => 'Now', 'size' => $p->margin < 0 ? 'high' : 'medium', 'link' => "/decisions/new?product={$p->id}&about=price", 'action' => 'Compare prices'])->all();
    }

    private static function money(Tenant $tenant, array $forecast, bool $may): array
    {
        $c = $may ? Cash::plan($tenant, $forecast) : ['lowest' => null];
        $list = [];
        if ($c['lowest'] && $c['lowest']['low'] < $c['least']) {
            $list[] = ['title' => $c['lowest']['low'] < 0 ? 'The money in the bank may not be enough' : 'The money in the bank may fall below your limit', 'text' => "About {$c['currency']} ".number_format($c['lowest']['low']).' if sales go badly.', 'when' => 'On '.date('j M', strtotime($c['lowest']['day'])), 'size' => 'high', 'link' => '/money', 'action' => 'See the plan'];
        }
        $late = Document::where('kind', 'invoice')->whereNull('paid_on')->where('due_on', '<', now($tenant->timezone)->toDateString())->count();
        if ($late) {
            $list[] = ['title' => $late === 1 ? 'An invoice is late' : "{$late} invoices are late", 'text' => 'You did not write down yet that it is paid.', 'when' => 'Now', 'size' => 'medium', 'link' => '/documents', 'action' => 'Look at it'];
        }

        return $list;
    }

    /** Sign-ins that end soon and cannot be renewed by the app itself. */
    private static function access(): array
    {
        return ChannelAccount::where('status', 'connected')->whereNotNull('expires_at')->whereBetween('expires_at', [now(), now()->addDays(14)])->get()
            ->filter(fn ($a) => empty($a->credentials['refresh_token']))->map(fn ($a) => ['title' => "Your sign-in to {$a->name} ends", 'text' => 'Then nothing can be read or published there.', 'when' => 'On '.$a->expires_at->format('j M'), 'size' => 'low', 'link' => "/connect/{$a->provider}", 'action' => 'Connect again'])->values()->all();
    }
}
