<?php

namespace App\Growth;

use App\Catalog\Matches;
use App\Catalog\Prices;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Target;
use App\Models\Task;
use App\Models\Tenant;
use App\Reports\Chances;
use App\Reports\Forecast;
use App\Support\Audit;
use App\Support\UserError;
use Carbon\CarbonImmutable;

/** From a goal to a plan: what will probably come by itself, which steps could close the gap, and on which days to look again. No AI. */
class Targets
{
    public const MOST = 30;

    private const STEPS = 6;

    /** Steps often help the same buyers, so their sum counts less. */
    private const TOGETHER = 0.9;

    /** Days a step of this size needs. */
    private const TAKES = ['small' => 4, 'medium' => 9, 'large' => 16];

    /** Below this share of where it should be, somebody should look. */
    private const LATE = 0.9;

    private ?array $shop = null;

    private ?array $items = null;

    private ?array $chances = null;

    public function __construct(private Tenant $tenant) {}

    /** The targets of this month and the next, with what is reached and what will probably come. */
    public function all(): array
    {
        return Target::where('month', '>=', $this->today()->startOfMonth()->subMonth()->toDateString())->with(['store:id,name', 'product:id,title,store_id,external_id,same_as'])->orderBy('month')->orderByRaw('store_id IS NOT NULL OR product_id IS NOT NULL')->orderBy('id')->get()
            ->map(fn ($t) => $this->row($t))->all();
    }

    public function row(Target $t): array
    {
        $now = $this->reached($t);
        $end = $this->end($t, $now);
        $over = CarbonImmutable::parse($t->month->toDateString(), $this->tenant->timezone)->endOfMonth()->lt($this->today());

        return $t->only(['id', 'amount', 'currency']) + ['month' => $t->month->toDateString(), 'name' => $t->product->title ?? $t->store->name ?? 'The whole shop', 'of' => $t->product_id ? 'product' : ($t->store_id ? 'channel' : 'shop'), 'now' => $now, 'end' => $end, 'over' => $over, 'started' => $t->started_at !== null,
            'state' => match (true) {
                $now >= $t->amount => 'reached', $over => 'missed', $end === null => 'unknown', $end['likely'] >= $t->amount => 'well', $end['high'] >= $t->amount => 'close', default => 'behind'
            }];
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::today($this->tenant->timezone);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} In the time of the shop */
    private function span(Target $t): array
    {
        $from = CarbonImmutable::parse($t->month->toDateString(), $this->tenant->timezone)->startOfDay();

        return [$from, $from->addMonth()];
    }

    private function reached(Target $t): float
    {
        [$from, $to] = array_map(fn ($d) => $d->utc(), $this->span($t));
        if (! $t->product_id) {
            return round((float) Order::whereNotIn('status', Order::LOST)->where('currency', $t->currency)->when($t->store_id, fn ($q) => $q->where('store_id', $t->store_id))->where('placed_at', '>=', $from)->where('placed_at', '<', $to)->sum('total'), 2);
        }
        $places = $t->product ? Matches::of($t->product)->get(['store_id', 'external_id']) : collect();

        return $places->isEmpty() ? 0.0 : round((float) OrderItem::sold()->where('orders.currency', $t->currency)->where('placed_at', '>=', $from)->where('placed_at', '<', $to)
            ->where(fn ($q) => $places->each(fn ($p) => $q->orWhere(fn ($w) => $w->where('orders.store_id', $p->store_id)->where('product_ref', $p->external_id))))->sum('order_items.total'), 2);
    }

    /** Where the month will probably end when nothing changes. Null when nobody can tell. */
    private function end(Target $t, float $now): ?array
    {
        $month = $this->month($t);
        $days = $this->left($t);

        return $month === null ? null : array_map(fn ($v) => round($now + $v * $days / 30), $month);
    }

    private function left(Target $t): int
    {
        [$from, $to] = $this->span($t);

        return max(0, (int) $this->today()->max($from)->diffInDays($to));
    }

    /** What 30 days bring, from the forecast. @return ?array{low: float, likely: float, high: float} */
    private function month(Target $t): ?array
    {
        $take = fn (?array $x) => $x && $x['likely'] !== null ? array_map(floatval(...), array_intersect_key($x, ['low' => 1, 'likely' => 1, 'high' => 1])) : null;
        if ($t->product_id) {
            $this->items ??= Forecast::products($this->tenant, 1000)['items'];
            $i = $t->product ? array_find($this->items, fn ($x) => $x['id'] === Matches::key($t->product) || $x['id'] === $t->product_id) : null;

            return $i && $i['price'] && $i['currency'] === $t->currency ? array_map(fn ($v) => $v * $i['price'], $take($i)) : null;
        }
        $this->shop ??= Forecast::shop($this->tenant);
        if ($this->shop['why'] !== null || $this->shop['currency'] !== $t->currency) {
            return null;
        }

        return $take($t->store_id ? array_find($this->shop['channels'], fn ($c) => $c['id'] === $t->store_id) : $this->shop);
    }

    /** @param array{month: string, amount: float, currency?: string, store_id?: ?int, product_id?: ?int} $d */
    public function save(array $d, ?Target $t = null): Target
    {
        $d = array_intersect_key($d, array_flip(['month', 'amount', 'store_id', 'product_id']));
        if (! $t) {
            $month = CarbonImmutable::parse($d['month'], 'UTC')->startOfMonth();
            $first = $this->today()->startOfMonth();
            if (! in_array($month->toDateString(), [$first->toDateString(), $first->addMonth()->toDateString()], true)) {
                throw new UserError('Choose this month or the next one.');
            }
            $d = ['month' => $month->toDateString(), 'currency' => Prices::rules($this->tenant)['currency']] + $d;
            if (Target::where('month', $d['month'])->where('store_id', $d['store_id'] ?? null)->where('product_id', $d['product_id'] ?? null)->exists()) {
                throw new UserError('There is already a target for this. Change that one.');
            }
            if (Target::where('month', $d['month'])->count() >= self::MOST) {
                throw new UserError('You have '.self::MOST.' targets for this month. Delete one first.');
            }
            $t = Target::create($d);
        } else {
            $t->update(['amount' => $d['amount']]);
        }
        // The goal on the first page is the same one, so both never say different things.
        if (! $t->store_id && ! $t->product_id && $t->month->toDateString() === $this->today()->startOfMonth()->toDateString()) {
            $this->tenant->update(['goals' => ['sales' => $t->amount, 'currency' => $t->currency] + ($this->tenant->goals ?? [])]);
        }
        Audit::log('target.saved', $this->row($t->load('store', 'product'))['name']);

        return $t;
    }

    /** One target with its plan. Before it starts, the steps are counted new each time. */
    public function plan(Target $t): array
    {
        $row = $this->row($t);
        $plan = $t->plan ?? ['steps' => $this->steps($t), 'from' => $row['now'], 'marks' => $this->marks($t, $row['now'])];
        $tasks = Task::whereIn('id', array_filter(array_column($plan['steps'], 'task_id')))->pluck('status', 'id');
        $plan['steps'] = array_map(fn ($s) => $s + ['done' => isset($s['task_id']) && ($tasks[$s['task_id']] ?? 'done') === 'done'], $plan['steps']);
        $sum = fn (string $k) => round(self::TOGETHER * array_sum(array_map(fn ($s) => $s['done'] ? 0 : ($s[$k] ?? 0), $plan['steps'])));
        $adds = ['low' => $sum('low'), 'likely' => round(($sum('low') + $sum('high')) / 2), 'high' => $sum('high')];
        $today = $this->today()->toDateString();
        $past = array_filter($plan['marks'], fn ($m) => $m['day'] <= $today);
        $mark = end($past) ?: null;
        $behind = $mark !== null && $row['now'] < self::LATE * $mark['amount'] && ! $row['over'];

        return ['target' => $row, 'plan' => $plan, 'adds' => $adds, 'with' => $row['end'] ? ['low' => $row['end']['low'] + $adds['low'], 'likely' => $row['end']['likely'] + $adds['likely'], 'high' => $row['end']['high'] + $adds['high']] : null,
            'late' => $behind ? $mark : null, 'more' => $t->started_at && ! $row['over'] ? $this->steps($t, array_column($plan['steps'], 'key')) : []];
    }

    /** Chances of the shop that fit this target and still help in this month. */
    private function steps(Target $t, array $have = []): array
    {
        [$from, $to] = $this->span($t);
        $start = $this->today()->max($from);
        $days = $this->left($t);
        $this->chances ??= Chances::find($this->tenant);
        $mine = $t->product ? Matches::of($t->product)->pluck('id')->all() : null;
        $there = $t->store_id ? Product::whereIn('id', array_filter(array_column($this->chances, 'product')))->where('store_id', $t->store_id)->pluck('id')->all() : null;
        $steps = [];
        foreach ($this->chances as $c) {
            $fits = ($mine ?? $there) === null || in_array($c['product'], $mine ?? $there, true);
            $until = $start->addDays(self::TAKES[$c['work']]);
            if (! $fits || in_array($c['key'], $have, true) || $until->gte($to)) {
                continue;
            }
            // Only the days after it is done count, unless it brings its money once.
            $part = $c['once'] ? 1 : min(1, max(0, $days - self::TAKES[$c['work']]) / 30);
            $steps[] = ['key' => $c['key'], 'title' => $c['title'], 'text' => $c['text'], 'link' => $c['link'], 'until' => $until->toDateString(), 'low' => $c['high'] === null ? null : round(($c['low'] ?? 0) * $part), 'high' => $c['high'] === null ? null : round($c['high'] * $part), 'product' => $c['product']];
        }

        return array_slice($steps, 0, self::STEPS);
    }

    /** Each Monday until the end of the month, with what should be reached by then. */
    private function marks(Target $t, float $now): array
    {
        [$from, $to] = $this->span($t);
        $start = $this->today()->max($from);
        $all = max(1, (int) $start->diffInDays($to));
        $marks = [];
        for ($day = $start->next(CarbonImmutable::MONDAY); $day->lt($to); $day = $day->addWeek()) {
            $marks[] = ['day' => $day->toDateString(), 'amount' => round($now + ($t->amount - $now) * $start->diffInDays($day) / $all)];
        }

        return [...$marks, ['day' => $to->subDay()->toDateString(), 'amount' => round($t->amount)]];
    }

    /** Starts the plan, or adds steps to a running one. Each step becomes a task with its day. @param list<string> $keys */
    public function start(Target $t, array $keys, int $user): void
    {
        $p = $this->plan($t);
        if ($p['target']['over']) {
            throw new UserError('This month is over.');
        }
        $offer = $t->started_at ? $p['more'] : $p['plan']['steps'];
        $steps = array_values(array_filter($offer, fn ($s) => in_array($s['key'], $keys, true)));
        if (! $steps) {
            throw new UserError('Choose at least one step.');
        }
        foreach ($steps as &$s) {
            // As a decision, the step also gets its look back after 30 days, and no longer shows up as a chance.
            $d = Decisions::save(['title' => $s['title'], 'choice' => 'Part of a plan', 'why' => $s['text'], 'key' => $s['key'], 'product_id' => $s['product'], 'low' => $s['low'], 'high' => $s['high'], 'currency' => $t->currency, 'task' => true, 'link' => $s['link']], $user);
            Task::whereKey($d->task_id)->update(['due_on' => $s['until'], 'title' => mb_substr($s['title'], 0, 250)]);
            $s['task_id'] = $d->task_id;
            unset($s['done']);
        }
        unset($s);
        $old = $t->started_at ? $t->plan : ['steps' => []] + $p['plan'];
        $t->update(['plan' => ['steps' => [...$old['steps'], ...$steps]] + $old, 'started_at' => $t->started_at ?? now()]);
        $this->chances = null;
        Audit::log('target.started', $p['target']['name'], ['steps' => count($steps)]);
    }

    /** Looks at running plans on their days. One message for each day that passed. */
    public static function check(Tenant $tenant): int
    {
        $me = new self($tenant);
        $today = $me->today()->toDateString();
        $n = 0;
        foreach (Target::whereNotNull('started_at')->where('month', '>=', $me->today()->startOfMonth()->subMonth()->toDateString())->with(['store:id,name', 'product:id,title,store_id,external_id,same_as'])->get() as $t) {
            $plan = $t->plan;
            $due = array_filter($plan['marks'], fn ($m) => $m['day'] < $today && empty($m['seen']));
            if (! $due) {
                continue;
            }
            $mark = end($due);
            $row = $me->row($t);
            $plan['marks'] = array_map(fn ($m) => $m['day'] < $today && empty($m['seen']) ? $m + ['seen' => true, 'was' => $row['now']] : $m, $plan['marks']);
            $t->update(['plan' => $plan]);
            $say = fn (float $v) => "{$t->currency} ".number_format($v);
            if ($row['now'] >= $t->amount) {
                Audit::alert("Goal reached: {$row['name']} has {$say($row['now'])}.", 'info', "/goals/{$t->id}");
            } elseif ($row['over']) {
                Audit::alert("The month is over. {$row['name']} reached {$say($row['now'])} of {$say($t->amount)}.", 'info', "/goals/{$t->id}");
            } elseif ($row['now'] < self::LATE * $mark['amount']) {
                Audit::alert("{$row['name']} is behind its goal: {$say($row['now'])} instead of {$say($mark['amount'])}. See what else could help.", 'warning', "/goals/{$t->id}");
            }
            $n++;
        }

        return $n;
    }
}
