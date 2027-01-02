<?php

namespace App\Reports;

use App\Catalog\Stock;
use App\Growth\Profit;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Order;
use App\Models\Problem;
use App\Models\ReportUpload;
use App\Models\Store;
use App\Models\Tenant;
use App\Platform\Features;
use Carbon\CarbonImmutable;

/** The state of the shop in five lines, and how old the figures behind it are. */
class Health
{
    private const DAYS = 180;

    public function __construct(private Profit $profit) {}

    public function show(Tenant $tenant): array
    {
        $why = Why::short($tenant);

        return ['why' => $why, 'parts' => array_values(array_filter([$this->sales($why), $this->stays($tenant), $this->stock(), $this->ads(), $this->buyers()])), 'sources' => $this->sources(), 'problems' => Problem::where('status', 'open')->count()];
    }

    private function sales(?array $why): array
    {
        return match (true) {
            $why === null => $this->part('Sales', null, 'Not enough orders to compare yet', '/connect'),
            $why['percent'] <= -10 => $this->part('Sales', false, abs($why['percent']).'% less than in the 30 days before', '/problems/why'),
            $why['percent'] >= 10 => $this->part('Sales', true, "{$why['percent']}% more than in the 30 days before", '/problems/why'),
            default => $this->part('Sales', true, 'About the same as in the 30 days before', '/problems/why'),
        };
    }

    private function stays(Tenant $tenant): ?array
    {
        if (! Features::on('profit', $tenant)) {
            return null;
        }
        $m = $this->profit->month($tenant);
        if (! $m['ready']) {
            return $this->part('Profit', null, 'Some costs are missing', '/analytics/profit');
        }
        $part = (int) round(100 * $m['profit'] / $m['sales']);

        return $this->part('Profit', $part >= $m['margin_goal'], $part < 0 ? 'You lose money on your sales' : "{$part} of 100 stay with you. Your goal is ".round($m['margin_goal']), '/analytics/profit');
    }

    private function stock(): array
    {
        if (! Order::exists()) {
            return $this->part('Stock', null, 'No orders to compare with yet', '/connect');
        }
        $soon = Stock::runningOut();
        $out = count(array_filter($soon, fn ($p) => $p['stock'] === 0));
        $rest = count($soon) - $out;
        $text = implode(', ', array_filter([$out ? "{$out} sold out" : null, $rest ? "{$rest} run out soon" : null]));

        return $this->part('Stock', ! $soon, $text ? ucfirst($text) : 'Nothing runs out soon', '/products/restock');
    }

    private function ads(): ?array
    {
        $ads = CampaignMetric::ads();
        if ($ads->isEmpty()) {
            return null;
        }
        $bad = Problem::whereIn('status', ['open', 'given'])->where('key', 'like', 'ads:%')->exists();
        $waste = $ads->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0 && isset($m->figures['sales']) && $m->figures['sales'] < $m->figures['spend'])->count();

        return match (true) {
            $bad => $this->part('Ads', false, 'They cost much more than usual', '/campaigns/ads'),
            $waste > 0 => $this->part('Ads', false, $waste === 1 ? 'One ad costs more than it sells' : "{$waste} ads cost more than they sell", '/campaigns/ads'),
            default => $this->part('Ads', true, 'No ad costs more than it sells', '/campaigns/ads'),
        };
    }

    private function buyers(): ?array
    {
        $each = Order::whereNotNull('buyer')->whereNotIn('status', Order::LOST)->where('placed_at', '>=', now()->subDays(self::DAYS))->select('tenant_id', 'buyer')->selectRaw('COUNT(*) as n')->groupBy('tenant_id', 'buyer');
        $r = Order::fromSub($each, 'orders')->selectRaw('COUNT(*) as people, SUM(CASE WHEN n > 1 THEN 1 ELSE 0 END) as again')->toBase()->first();

        return $r->people < 20 ? null : $this->part('Customers', null, round(100 * $r->again / $r->people).' of 100 bought again in half a year', '/analytics/buyers');
    }

    /** @param ?bool $good Null: only a fact, or not known */
    private function part(string $name, ?bool $good, string $text, string $link): array
    {
        return compact('name', 'good', 'text', 'link');
    }

    /** @return list<array{name: string, text: string, state: string, link: string}> state: fresh, old or broken */
    private function sources(): array
    {
        $last = ReportUpload::where('kind', 'orders')->groupBy('store_id')->selectRaw('store_id, MAX(created_at) as at')->toBase()->pluck('at', 'store_id')->map(fn ($at) => CarbonImmutable::parse($at, 'UTC'));
        $ago = fn ($at) => match (true) {
            $at === null => 'Nothing read yet', ($h = (int) $at->diffInHours(now())) < 1 => 'Read less than an hour ago', $h < 48 => 'Read '.$h.($h === 1 ? ' hour ago' : ' hours ago'), default => 'Read '.intdiv($h, 24).' days ago'
        };
        $row = fn (string $name, string $text, string $state, string $link) => compact('name', 'text', 'state', 'link');
        $stores = Store::where('status', '!=', 'disconnected')->where('platform', '!=', 'web')->orderBy('name')->get()->map(fn ($s) => match (true) {
            $s->mode !== 'live' => $row($s->name, isset($last[$s->id]) ? 'Report uploaded '.$last[$s->id]->format('j M') : 'No order report yet', isset($last[$s->id]) && $last[$s->id]->gt(now()->subDays(10)) ? 'fresh' : 'old', "/connect/report/{$s->platform}"),
            $s->status !== 'connected' => $row($s->name, 'The connection is broken', 'broken', "/connect/{$s->platform}"),
            default => $row($s->name, $ago($s->last_synced_at), $s->last_synced_at?->gt(now()->subDay()) ? 'fresh' : 'old', "/connect/{$s->platform}"),
        });
        $accounts = ChannelAccount::whereIn('provider', ['google', 'meta', 'amazonads'])->where('status', '!=', 'disconnected')->get(['id', 'provider', 'name', 'status', 'synced_at'])->map(fn ($a) => $row(['google' => 'Google', 'meta' => 'Meta', 'amazonads' => 'Amazon ads'][$a->provider],
            $a->status === 'connected' ? $ago($a->synced_at) : 'The connection is broken', $a->status !== 'connected' ? 'broken' : ($a->synced_at?->gt(now()->subDay()) ? 'fresh' : 'old'), "/connect/{$a->provider}"));

        return $stores->concat($accounts)->values()->all();
    }
}
