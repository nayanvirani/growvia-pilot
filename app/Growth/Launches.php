<?php

namespace App\Growth;

use App\Catalog\Matches;
use App\Models\Idea;
use App\Models\Launch;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Task;
use App\Models\Tenant;
use App\Reports\Forecast;
use App\Support\Audit;
use App\Support\UserError;
use Carbon\CarbonImmutable;

/** From an idea to the first 30 days: steps with a day, the money, and what counts as working. No AI decides, and nothing is ordered. */
class Launches
{
    public const MOST = 30;

    /** Days after the first day of selling on which we look. */
    private const LOOK = [14, 30];

    /** @param array{name: string, price: float, cost: float, pieces: int, ads?: ?float, expect?: ?int, start_on: string} $d */
    public static function save(array $d, Tenant $tenant, ?Idea $idea = null, ?Launch $l = null): Launch
    {
        if ($l && $l->status !== 'plan') {
            throw new UserError('This plan is already running.');
        }
        $in = array_diff_key($d, ['start_on' => 1]);
        $c = Scenarios::count('launch', $in, $tenant);
        if ($c['missing']) {
            throw new UserError($c['missing']['text']);
        }
        if (! $l && Launch::count() >= self::MOST) {
            throw new UserError('You have '.self::MOST.' launch plans. Delete one first.');
        }
        $all = ['name' => $d['name'], 'input' => $in, 'result' => $c['result'], 'currency' => $c['currency'], 'start_on' => $d['start_on'], 'steps' => self::steps($in, CarbonImmutable::parse($d['start_on']), $tenant)];
        $l ? $l->update($all) : $l = Launch::create($all + ['idea_id' => $idea?->id]);
        Audit::log('launch.saved', $l->name);

        return $l->refresh();
    }

    /** Counted back from the first day of selling. */
    private static function steps(array $in, CarbonImmutable $start, Tenant $tenant): array
    {
        $lead = $tenant->outlook['lead_days'] ?? Suppliers::days() ?? Forecast::LEAD;
        $ads = (float) ($in['ads'] ?? 0);
        $step = fn (string $key, string $title, string $text, int $days, ?string $link = null) => ['key' => $key, 'title' => $title, 'text' => $text, 'on' => $start->addDays($days)->toDateString(), 'link' => $link];

        return [
            $step('offer', 'Compare the offers of your suppliers', 'Price, fewest pieces and days to deliver.', -$lead - 21, '/new-products/suppliers'),
            $step('sample', 'Order a sample', 'Look at it before you order more.', -$lead - 18),
            $step('order', "Order {$in['pieces']} pieces", "They need about {$lead} days. The agent never orders anything.", -$lead - 3, '/new-products/suppliers'),
            $step('shop', 'Add the product to your shop', 'Then choose it in this plan, so we can measure it.', -7),
            $step('listing', 'Write the listing', 'The AI writes a draft for your shop and each marketplace. You approve it.', -6, '/products'),
            $step('pictures', 'Take 5 pictures', 'One alone, one in use, one with a size, two close.', -6, '/studio'),
            $step('price', 'Set the price', 'You planned '.number_format((float) $in['price']).'.', -3, '/products/prices'),
            $step('posts', 'Three posts and one e-mail', 'To people who agreed to get e-mails.', 0, '/studio'),
            ...($ads > 0 ? [$step('ads', 'A small ad for 14 days', 'At most '.number_format($ads / 30).' a day. You approve it.', 1, '/campaigns/ads')] : []),
        ];
    }

    /** @return array{need14: int, need30: int} What counts as working: the careful case. */
    public static function goal(Launch $l): array
    {
        $n = max(1, (int) ceil(($l->result['low']['pieces'] + $l->result['likely']['pieces']) / 2));

        return ['need14' => max(1, (int) floor($n * 0.4)), 'need30' => $n];
    }

    public static function begin(Launch $l): void
    {
        if ($l->status !== 'plan') {
            throw new UserError('This plan is already running.');
        }
        $today = now()->toDateString();
        $steps = array_map(fn ($s) => $s + ['task_id' => Task::create(['type' => 'launch', 'title' => mb_substr("{$l->name}: {$s['title']}", 0, 250), 'details' => $s['text'], 'due_on' => max($today, $s['on']), 'link' => "/new-products/launches/{$l->id}"])->id], $l->steps);
        $l->update(['steps' => $steps, 'status' => 'running']);
        $l->idea_id && Idea::whereKey($l->idea_id)->update(['status' => 'planned']);
        Audit::log('launch.started', $l->name);
    }

    public static function one(Launch $l): array
    {
        $done = Task::whereIn('id', array_filter(array_column($l->steps, 'task_id')))->pluck('status', 'id');
        $p = $l->product_id ? Product::find($l->product_id, ['id', 'title', 'store_id', 'external_id', 'same_as']) : null;

        return $l->only(['id', 'name', 'input', 'result', 'currency', 'status', 'looked', 'idea_id']) + ['money' => $l->result['money'], 'start_on' => $l->start_on->toDateString(), 'goal' => self::goal($l), 'product' => $p?->only(['id', 'title']), 'sold' => $p ? self::sold($p, $l, 30) : null,
            'steps' => array_map(fn ($s) => $s + ['done' => isset($s['task_id']) && ($done[$s['task_id']] ?? 'done') === 'done'], $l->steps)];
    }

    private static function sold(Product $p, Launch $l, int $days): int
    {
        $places = Matches::of($p)->get(['store_id', 'external_id']);

        return (int) OrderItem::sold()->where('placed_at', '>=', $l->start_on)->where('placed_at', '<', $l->start_on->copy()->addDays($days))
            ->where(fn ($q) => $places->each(fn ($x) => $q->orWhere(fn ($w) => $w->where('orders.store_id', $x->store_id)->where('product_ref', $x->external_id))))->sum('quantity');
    }

    /** After 14 and 30 days: does it work? Without a chosen product there is nothing to measure. */
    public static function check(): int
    {
        $n = 0;
        foreach (Launch::where('status', 'running')->where('start_on', '<=', now()->subDays(self::LOOK[0])->toDateString())->get() as $l) {
            $looked = $l->looked ?? [];
            $goal = self::goal($l);
            $p = $l->product_id ? Product::find($l->product_id, ['id', 'store_id', 'external_id', 'same_as']) : null;
            foreach (self::LOOK as $days) {
                if (isset($looked["d{$days}"]) || $l->start_on->copy()->addDays($days)->isFuture()) {
                    continue;
                }
                $sold = $p ? self::sold($p, $l, $days) : null;
                $need = $goal["need{$days}"];
                $looked["d{$days}"] = ['sold' => $sold, 'need' => $need];
                $say = match (true) {
                    $sold === null => "{$l->name} should be on sale for {$days} days now. Choose the product in the plan, so we can measure it.", $sold >= $need => "{$l->name} works: {$sold} pieces in {$days} days. You wanted {$need}.",
                    default => "{$l->name} sold {$sold} of {$need} pieces in {$days} days. Try new pictures or another price, or stop it."
                };
                Audit::alert($say, $sold !== null && $sold < $need ? 'warning' : 'info', "/new-products/launches/{$l->id}");
                $n++;
            }
            $l->update(['looked' => $looked, 'status' => isset($looked['d30']) ? 'done' : 'running']);
        }

        return $n;
    }
}
