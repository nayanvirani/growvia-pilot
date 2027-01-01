<?php

namespace App\Growth;

use App\Agent\Agent;
use App\Ai\AiException;
use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Catalog\Prices;
use App\Catalog\Stock;
use App\Guard\Rules;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\ContentItem;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ShopFact;
use App\Models\Store;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\WeekPlan;
use App\Platform\Features;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Reports\Sales;
use App\Stores\Markets;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The plan for a week. The tasks and every figure in them are counted here. The AI only says which ones matter
 * most and writes the sentence above them, so it cannot make up a number or a promise.
 */
class Planner
{
    private const MOST = 7;

    /** What comes first for each kind of business, when the AI gives no order. */
    private const FIRST = ['export' => ['messages', 'buyers'], 'marketplace' => ['listings', 'prices'], 'shop' => ['listings', 'posts'], 'agency' => []];

    public function __construct(private TenantContext $context, private AiRouter $ai, private Prompts $prompts, private Agent $agent, private Rules $guard) {}

    /** Tasks that pay off several weeks in a row while there is enough left to do: key => how much one week takes. */
    private const AGAIN = ['listings' => 5, 'messages' => 6];

    private const NEXT = ['listings' => 'Write better texts for the next products', 'messages' => 'Write to the next matching companies', 'posts' => 'Write 3 more posts'];

    private const PER_WEEK = 3;

    /**
     * The next 30 days, spread over four weeks. Counted now and not saved: each Monday the real plan is made from fresh figures.
     */
    public function month(): array
    {
        $tenant = $this->context->tenant();
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
        $weeks = array_map(fn ($i) => ['from' => $today->addDays(7 * $i)->toDateString(), 'to' => $today->addDays($i === 3 ? 29 : 7 * $i + 6)->toDateString(), 'tasks' => []], range(0, 3));
        $single = 0;
        foreach ($this->candidates($tenant) as $c) {
            $task = array_intersect_key($c, array_flip(['key', 'title', 'why', 'expected', 'sure', 'minutes', 'kind', 'link']));
            $times = $c['key'] === 'posts' ? 4 : (isset(self::AGAIN[$c['key']]) ? min(4, (int) ceil($c['all'] / self::AGAIN[$c['key']])) : 0);
            if ($times) {
                for ($i = 0; $i < $times; $i++) {
                    $weeks[$i]['tasks'][] = $i ? ['title' => self::NEXT[$c['key']], 'why' => 'So that it goes on.'] + $task : $task;
                }
            } else {
                $weeks[min(3, intdiv($single++, self::PER_WEEK))]['tasks'][] = $task;
            }
        }
        $done = $today->day;
        $goals = array_map(function ($g) use ($done, $today) {
            // In the first days of a month nobody can tell yet.
            $end = $g['key'] === 'listings' ? null : ($done >= 7 ? round($g['now'] / $done * $today->daysInMonth) : null);

            return $g + ['end' => $end, 'state' => $g['now'] >= $g['goal'] ? 'reached' : ($end === null ? 'early' : ($end >= $g['goal'] ? 'well' : 'behind'))];
        }, app(Growth::class)->goals($tenant));

        return ['weeks' => array_map(fn ($w) => $w + ['minutes' => array_sum(array_column($w['tasks'], 'minutes'))], $weeks), 'goals' => $goals];
    }

    /** What could be done now, the most useful first. */
    public function candidates(Tenant $tenant): array
    {
        $list = [];
        $add = function (string $key, string $title, string $why, string $expected, string $sure, int $minutes, array $more) use (&$list) {
            $list[] = ['key' => $key, 'title' => $title, 'why' => $why, 'expected' => $expected, 'sure' => $sure, 'minutes' => $minutes] + $more + ['kind' => 'manual', 'link' => null, 'step' => null, 'base' => null];
        };
        $n = fn (int $n, string $one, ?string $more = null) => "{$n} ".($n === 1 ? $one : ($more ?? "{$one}s"));
        $agent = fn (string $step, array $args, array $link, array $base = []) => ['kind' => 'agent', 'step' => ['key' => $step, 'args' => $args], 'link' => $link, 'base' => $base];

        foreach (array_slice(Trouble::broken()->all(), 0, 2) as $b) {
            $add('connection', "Repair the connection to {$b['name']}", 'It stopped working, so its figures are old and nothing goes out there.', 'Fresh figures and working posts again', 'high', 2, ['link' => ['Repair', "/connect/{$b['provider']}"], 'base' => ['provider' => $b['provider']]]);
        }
        foreach (array_slice(Stock::runningOut(), 0, 2) as $p) {
            $week = (int) round($p['units'] * 7 / $p['days']);
            $add('restock', 'Restock '.mb_strimwidth($p['title'], 0, 80, '…'), $p['stock'] === 0 ? 'It sells well and is sold out.' : "{$n($p['stock'], 'piece')} left. Sold out in about {$n($p['left'], 'day')}.", "keeps about {$n(max(1, $week), 'sold piece')} a week", 'high', 5, ['link' => ['Restock list', '/products/restock'], 'base' => ['product' => $p['id'], 'stock' => $p['stock']]]);
        }
        $pending = Approval::open()->count();
        if ($pending) {
            $add('approvals', "Check {$n($pending, 'thing')} your agent prepared", 'They wait for your yes before they can help you.', 'The good ones go live', 'high', min(30, 2 * $pending), ['link' => ['Check them', '/approvals'], 'base' => ['pending' => $pending]]);
        }

        $open = ContentItem::where('type', 'listing')->whereIn('status', ['draft', 'review', 'approved'])->whereNotNull('product_id')->select('product_id');
        $weak = Product::where('status', 'active')->where('score', '<', 80)->whereNotIn('id', $open)->whereDoesntHave('store', fn ($q) => $q->where('status', 'disconnected'))->orderBy('score');
        if ($count = (clone $weak)->count()) {
            $ids = (clone $weak)->limit(5)->pluck('id')->all();
            $known = array_filter(Sales::listings(), fn ($r) => $r['before'] !== null);
            [$before, $after] = [array_sum(array_column($known, 'before')), array_sum(array_column($known, 'after'))];
            $add('listings', 'Write better texts for '.$n(count($ids), 'product'), "{$n($count, 'listing')} ".($count === 1 ? 'scores' : 'score').' below 80 of 100.', $known ? "After your last new texts these products sold {$after} pieces, {$before} before" : 'clearer pages. Your first new texts will show how much that brings', $known ? 'medium' : 'low', 2 * count($ids), $agent('listings', ['ids' => $ids], ['See the products', '/products'], ['products' => $ids]) + ['all' => $count]);
        }

        $written = ContentItem::where('type', 'outreach')->whereNotNull('lead_id')->select('lead_id');
        $fitting = Lead::whereIn('status', ['new', 'qualified'])->where('fit_score', '>=', 60)->whereNotIn('id', $written)->count();
        if ($fitting) {
            $take = min(6, $fitting);
            $answers = Lead::whereIn('status', ['contacted', 'replied', 'opportunity', 'won', 'lost'])->groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status');
            [$all, $yes] = [$answers->sum(), ($answers['replied'] ?? 0) + ($answers['opportunity'] ?? 0) + ($answers['won'] ?? 0)];
            $add('messages', "Write to {$n($take, 'matching company', 'matching companies')}", "{$n($fitting, 'company fits', 'companies fit')} your ideal customer and got no message yet.", $all >= 10 ? "{$yes} of {$all} companies answered you so far" : 'few companies answer a first message. Yours will show how many', 'low', 2 * $take, $agent('outreach', ['count' => $take], ['See the companies', '/leads'], ['contacted' => $all, 'answered' => $yes]) + ['all' => $fitting]);
        } elseif (Icp::exists() && Providers::ready('directory') && Lead::where('created_at', '>=', now()->subDays(14))->doesntExist()) {
            $add('buyers', 'Look for 10 new companies', 'No new company came in for two weeks.', 'up to 10 companies to look at', 'medium', 10, $agent('buyers', ['count' => 10], ['Lead Finder', '/leads']));
        }

        $hasShop = Product::exists() || ! empty($tenant->profile['products']);
        if ($hasShop && ContentItem::whereIn('type', ['social_caption', 'pin'])->whereBetween('scheduled_at', [now(), now()->addDays(7)])->whereNotIn('status', ['rejected'])->doesntExist()) {
            $add('posts', 'Write 3 posts', 'No post is planned for the next 7 days.', 'your shop stays visible. Visits are counted after they go out', 'low', 5, $agent('content', ['count' => 3], ['Calendar', '/studio/calendar']));
        }
        foreach (CampaignMetric::where('source', 'google_ads')->latest('id')->limit(100)->get()->filter(fn ($m) => ($m->figures['spend'] ?? 0) > 0 && ! ($m->figures['results'] ?? $m->figures['conversions'] ?? 0) && ($m->figures['clicks'] ?? 0) >= 20)->sortByDesc(fn ($m) => $m->figures['spend'])->take(1) as $m) {
            $spend = (int) round($m->figures['spend']);
            $money = trim(($m->figures['currency'] ?? '').' ');
            $add('ad', 'Look at the ad “'.mb_strimwidth($m->campaign_name, 0, 60, '…').'”', "{$money} {$spend} spent in 30 days, and Google counted no result.", "saves about {$money} ".(int) round($spend * 7 / 30).' a week if you stop it', 'medium', 5, ['link' => ['See the figures', '/analytics'], 'base' => ['campaign' => $m->campaign_name, 'spend' => $spend]]);
        }
        if ($tenant->pricing !== null && $losing = DB::query()->fromSub(Prices::list(Prices::rules($tenant))->reorder(), 'p')->where('margin', '<', 0)->count()) {
            $shop = Store::where('mode', 'live')->whereIn('platform', Markets::with('prices'))->where('status', 'connected')->exists();
            $add('prices', "Check the price of {$n($losing, 'product')}", 'You lose money on each piece you sell.', 'less loss on each piece', 'high', 2 * min(5, $losing), $shop ? $agent('prices', ['count' => 5], ['Price check', '/products/prices']) : ['link' => ['Price check', '/products/prices']]);
        }
        $due = Task::where('type', 'follow_up')->where('status', 'open')->where('due_on', '<=', now()->addDays(7)->toDateString())->count();
        if ($due) {
            $add('follow_up', "Remind {$n($due, 'company', 'companies')}", 'They got a message and did not answer yet.', 'some answer only to a reminder', 'low', 3 * $due, ['link' => ['Open tasks', '/tasks']]);
        }
        if ($asked = ShopFact::whereIn('status', ['asked', 'check'])->count()) {
            $add('facts', "Answer {$n($asked, 'question')} from your AI", 'It only writes what you confirmed.', 'more exact texts', 'high', $asked, ['link' => ['Answer', '/agent/knowledge'], 'base' => ['open' => $asked]]);
        }
        if (Order::exists() && Figures::visits() === null) {
            $add('visits', 'Connect Google Analytics', 'Nobody can see yet how many people visit your shop.', 'you see whether visits or your pages hold you back', 'high', 5, ['link' => ['Connect', '/connect/google'], 'base' => ['provider' => 'google']]);
        }

        if (($bad = $tenant->page_check['result']['now'] ?? 0) && Features::on('pages', $tenant)) {
            $add('pages', "Repair {$n($bad, 'page')} for Google", 'Google may not find or show them as they are now.', 'these pages can be found again', 'medium', 5 * min(6, $bad), ['link' => ['See what to do', '/research/google'], 'base' => ['pages' => $bad]]);
        }

        $list = array_values(array_filter($list, fn ($t) => ! $t['step'] || (config('growvia.agent.enabled') && $this->guard->may(Agent::kindOf($t['step']['key'])) !== 'never')));
        $first = self::FIRST[$tenant->kind ?? 'shop'];
        $urgent = ['connection', 'restock', 'prices', 'approvals'];
        $rank = fn ($t) => in_array($t['key'], array_slice($urgent, 0, 2), true) ? 0 : (in_array($t['key'], $first, true) ? 1 : (in_array($t['key'], $urgent, true) ? 2 : 3));
        usort($list, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $list;
    }

    /** Plans the running week. What was started or done in it already stays. */
    public function make(bool $first = false): WeekPlan
    {
        $tenant = $this->context->tenant();
        $ideas = $this->candidates($tenant);
        $week = $this->monday($tenant);
        $plan = WeekPlan::where('starts_on', $week)->first();
        $kept = array_values(array_filter($plan?->tasks ?? [], fn ($t) => $t['status'] !== 'open'));
        $ideas = array_values(array_filter($ideas, fn ($i) => ! array_any($kept, fn ($k) => self::same($k, $i))));
        $headline = $this->limit($tenant, $ideas);
        if (count($ideas) > 1) {
            try {
                // Nothing that comes from the owner's costs goes to an AI.
                $request = $this->prompts->weekPlan(array_map(fn ($i, $at) => ['id' => $at, 'task' => $i['title']] + ($i['key'] === 'prices' ? [] : ['why' => $i['why'], 'expected' => $i['expected'], 'sure' => $i['sure']]) + ['minutes' => $i['minutes']], $ideas, array_keys($ideas)), $headline, $tenant->kind);
                $answer = $this->ai->run($request)->data;
                $order = array_values(array_unique(array_filter($answer['order'], fn ($at) => isset($ideas[$at]))));
                $rest = array_diff(array_keys($ideas), $order);
                $ideas = array_map(fn ($at) => $ideas[$at], [...$order, ...$rest]);
                if (trim($answer['headline']) !== '' && ! Numbers::unknown($answer['headline'], [$headline, $ideas])) {
                    $headline = trim($answer['headline']);
                }
            } catch (AiException|UserError) {
                // No credits or no AI right now: the order above is a good plan too.
            }
        }
        $tasks = array_map(fn ($i) => $i + ['status' => 'open', 'run_id' => null, 'at' => null, 'task_id' => null], array_slice($ideas, 0, max(0, self::MOST - count($kept))));
        $data = ['headline' => mb_substr($headline, 0, 500), 'tasks' => [...$kept, ...$tasks], 'first' => $first || ($plan->first ?? false), 'source' => ['until' => now()->toIso8601String(), 'missing' => Figures::missing()], 'approved_at' => null];
        $plan = WeekPlan::updateOrCreate(['starts_on' => $week], $data);
        Audit::log('week.planned', null, ['tasks' => count($plan->tasks)]);

        return $plan;
    }

    private static function same(array $a, array $b): bool
    {
        return $a['key'] === $b['key'] && ($a['key'] !== 'restock' || $a['base']['product'] === $b['base']['product']) && ($a['key'] !== 'connection' || $a['base'] === $b['base']);
    }

    private function monday(Tenant $tenant): string
    {
        return CarbonImmutable::now($tenant->timezone)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }

    /** What holds the shop back most, as far as the figures show it. */
    private function limit(Tenant $tenant, array $ideas): string
    {
        $visits = Figures::visits();
        $orders = Order::whereNotIn('status', Order::LOST)->where('placed_at', '>=', now()->subDays(30))->count();
        $keys = array_column($ideas, 'key');

        return match (true) {
            ! Product::exists() => 'Your products are not here yet. Add them first, then the plan gets better.',
            in_array('connection', $keys, true) => 'A connection is broken, so some figures are old. Repair it first.',
            in_array('restock', $keys, true) => 'Something that sells well runs out soon. Restock it first.',
            $visits !== null && $visits >= 300 && $orders < $visits / 100 => "Many people visit, but few buy: {$visits} visits and {$orders} orders in 30 days. So better product pages come first.",
            $visits !== null && $visits < 300 => "Few people find your shop: {$visits} visits in 30 days. So being seen comes first.",
            in_array('approvals', $keys, true) => 'Good work is ready and waits for your yes.',
            in_array('listings', $keys, true) => 'Some product pages do not say enough yet. Better ones come first.',
            $ideas !== [] => 'Nothing big is in your way. These tasks help the most.',
            default => 'Nothing needs to be done this week. The plan starts again on Monday.',
        };
    }

    /* ---------- working on it ---------- */

    /** Gives one task, or all open ones, to the agent. What only the owner can do becomes a normal task. */
    public function start(WeekPlan $plan, ?int $index = null): void
    {
        $tasks = $plan->tasks;
        $chosen = array_filter($tasks, fn ($t, $i) => $t['status'] === 'open' && ($index === null || $i === $index), ARRAY_FILTER_USE_BOTH);
        $mine = array_filter($chosen, fn ($t) => $t['kind'] === 'agent');
        if ($index !== null && ! $mine) {
            throw new UserError('This one is for you. Mark it as done when it is finished.');
        }
        if ($mine) {
            $run = $this->agent->tasks($index === null ? 'Plan for this week' : reset($mine)['title'], array_map(fn ($t) => $t['step'] + ['title' => $t['title'], 'about' => $t['why']], array_values($mine)));
            foreach (array_keys($mine) as $at => $i) {
                $tasks[$i] = ['status' => 'started', 'run_id' => $run->id, 'run_step' => $at, 'at' => now()->toIso8601String()] + $tasks[$i];
            }
        }
        if ($index === null) {
            foreach (array_keys(array_diff_key($chosen, $mine)) as $i) {
                $tasks[$i]['task_id'] ??= Task::create(['type' => 'plan', 'title' => mb_substr($tasks[$i]['title'], 0, 250), 'details' => $tasks[$i]['why'], 'link' => $tasks[$i]['link'][1] ?? null, 'due_on' => $plan->starts_on->addDays(6)->toDateString()])->id;
            }
            $plan->approved_at = now();
        }
        $plan->tasks = $tasks;
        $plan->save();
    }

    public function done(WeekPlan $plan, int $index): void
    {
        $tasks = $plan->tasks;
        if (($tasks[$index]['status'] ?? null) !== 'open') {
            throw new UserError('This task was already started or done.');
        }
        $tasks[$index] = ['status' => 'done', 'at' => now()->toIso8601String()] + $tasks[$index];
        if ($tasks[$index]['task_id']) {
            Task::whereKey($tasks[$index]['task_id'])->update(['status' => 'done']);
        }
        $plan->update(['tasks' => $tasks]);
    }

    /* ---------- reading it ---------- */

    public function show(): array
    {
        $week = $this->monday($this->context->tenant());
        $plan = WeekPlan::where('starts_on', $week)->first();
        $last = WeekPlan::where('starts_on', '<', $week)->latest('starts_on')->first();

        return [
            'plan' => $plan ? $plan->only(['id', 'headline', 'first', 'source', 'approved_at']) + ['starts_on' => $plan->starts_on->toDateString(), 'tasks' => $this->current($plan)] : null,
            'last' => $last ? ['starts_on' => $last->starts_on->toDateString(), 'rows' => array_map(fn ($t) => ['title' => $t['title'], 'expected' => $t['expected'], 'happened' => $this->happened($t)], $this->current($last))] : null,
        ];
    }

    /** Adds how far the agent and the owner are. */
    private function current(WeekPlan $plan): array
    {
        $runs = AgentRun::whereIn('id', array_filter(array_column($plan->tasks, 'run_id')))->get(['id', 'status', 'steps'])->keyBy('id');
        $done = Task::whereIn('id', array_filter(array_column($plan->tasks, 'task_id')))->where('status', 'done')->pluck('id')->all();

        return array_map(function ($t) use ($runs, $done) {
            if ($t['status'] === 'open' && in_array($t['task_id'], $done, true)) {
                $t['status'] = 'done';
            }
            if ($t['status'] !== 'started') {
                return $t;
            }
            $run = $runs[$t['run_id']] ?? null;
            $step = $run->steps[$t['run_step'] ?? 0] ?? null;
            $state = $step['status'] ?? 'failed';
            $over = ! $run || in_array($run->status, ['done', 'stopped'], true);

            return ['status' => match (true) {
                $state === 'done' => 'done', in_array($state, ['failed', 'skipped'], true) => 'failed', $over => 'failed', default => 'started'
            }, 'note' => $step['note'] ?? ($over ? 'The agent was stopped before this.' : null), 'link' => $state === 'done' && ($step['link'] ?? null) ? ['See the result', $step['link']] : $t['link']] + $t;
        }, $plan->tasks);
    }

    /** What the figures say since a task was done. Only counted things, and no claim that the task was the reason. */
    private function happened(array $t): string
    {
        if ($t['status'] !== 'done') {
            return ['open' => 'Not done', 'started' => 'Still working on it', 'failed' => 'Did not work: '.($t['note'] ?? '')][$t['status']];
        }
        $at = CarbonImmutable::parse($t['at'] ?? now());
        $base = $t['base'] ?? [];

        return match ($t['key']) {
            'listings' => $this->pieces($base['products'] ?? [], $at),
            'restock' => ($p = Product::find($base['product'])) ? "Stock is {$p->stock} now, it was {$base['stock']}" : 'The product is gone',
            'messages' => Lead::whereHas('events', fn ($q) => $q->where('type', 'status')->where('text', 'contacted')->where('created_at', '>=', $at))->count().' contacted, '.Lead::whereHas('events', fn ($q) => $q->where('type', 'status')->where('text', 'replied')->where('created_at', '>=', $at))->count().' answered',
            'posts' => ContentItem::where('agent_run_id', $t['run_id'])->where('status', 'published')->count().' of '.ContentItem::where('agent_run_id', $t['run_id'])->count().' posts are out',
            'buyers' => Lead::where('created_at', '>=', $at)->count().' new companies',
            'approvals' => Approval::open()->count().' wait now',
            'pages' => (Tenant::find($this->context->id())->page_check['result']['now'] ?? 0)." pages need a repair now, {$base['pages']} before",
            'facts' => ShopFact::whereIn('status', ['asked', 'check'])->count().' questions are open now',
            'ad' => ($m = CampaignMetric::where('source', 'google_ads')->where('campaign_name', $base['campaign'])->latest('id')->first()) ? 'Spent '.(int) round($m->figures['spend'] ?? 0)." in the last 30 days, {$base['spend']} before" : 'No spending any more',
            'visits', 'connection' => in_array($base['provider'] ?? '', array_column(Trouble::broken()->all(), 'provider'), true) ? 'Still not working' : 'Done',
            default => $t['note'] ?? 'Done',
        };
    }

    /** Sold pieces in the same number of days before and after. */
    private function pieces(array $ids, CarbonImmutable $at): string
    {
        $days = min(28, (int) $at->diffInDays(now()));
        $products = Product::whereIn('id', $ids)->get(['store_id', 'external_id']);
        if ($days < 3 || $products->isEmpty()) {
            return 'Written. Too early to see a difference';
        }
        $sum = OrderItem::sold()->where(fn ($q) => $products->each(fn ($p) => $q->orWhere(fn ($w) => $w->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id))))->where('placed_at', '>=', $at->subDays($days))->where('placed_at', '<', $at->addDays($days))
            ->selectRaw('COALESCE(SUM(CASE WHEN placed_at < ? THEN quantity ELSE 0 END), 0) as earlier, COALESCE(SUM(CASE WHEN placed_at >= ? THEN quantity ELSE 0 END), 0) as later', [$at, $at])->toBase()->first();

        return (int) $sum->later." pieces sold in {$days} days, ".(int) $sum->earlier.' in the same time before';
    }
}
