<?php

namespace App\Reports;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Ai\Writer;
use App\Catalog\Stock;
use App\Growth\Sending;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Enquiry;
use App\Models\Order;
use App\Models\SocialMessage;
use App\Models\Task;
use App\Models\Tenant;
use App\Platform\Features;
use App\Platform\Trouble;
use Carbon\CarbonImmutable;

/** A few lines every morning: how yesterday went and what needs somebody today. Everything is counted; an AI may only word it. */
class Briefing
{
    /** Hour of the workspace from which on it is written. */
    public const HOUR = 7;

    private const MOST = 5;

    /** Days of orders behind the word "usual". */
    private const USUAL = 28;

    public function __construct(private AiRouter $ai, private Prompts $prompts) {}

    public static function due(Tenant $tenant): bool
    {
        $now = now($tenant->timezone);

        return $tenant->daily_brief !== 'off' && $now->hour >= self::HOUR && ($tenant->briefing['day'] ?? null) !== $now->toDateString() && Features::on('brief', $tenant);
    }

    /** The one of today, or null while there is none. */
    public static function today(Tenant $tenant): ?array
    {
        $b = $tenant->briefing;

        return $tenant->daily_brief !== 'off' && isset($b['headline']) && $b['day'] === now($tenant->timezone)->toDateString() && Features::on('brief', $tenant) ? $b : null;
    }

    /** @return array{day: string, headline: string, todo: list<array{text: string, link: string}>, ai: bool} */
    public function write(Tenant $tenant, bool $ai): array
    {
        $orders = self::yesterday($tenant->timezone);
        $todo = self::todo($tenant);
        $request = $this->prompts->briefing($orders, array_column($todo, 'text'));
        $plain = ($request->template)()['headline'];
        $text = null;
        if ($ai && ($todo || $orders['orders'])) { // A quiet day is not worth a credit.
            $text = trim($this->ai->run($request)->data['headline']);
            // A wrong figure would be worse than a dry sentence.
            $text = $text === '' || Writer::invented($request->prompt, $text) ? null : mb_substr($text, 0, 600);
        }
        $brief = ['day' => now($tenant->timezone)->toDateString(), 'headline' => $text ?? $plain, 'todo' => $todo, 'ai' => $text !== null];
        $tenant->update(['briefing' => $brief]);

        return $brief;
    }

    /** @return array{orders: int, sales: list<string>, usual: ?int} */
    private static function yesterday(string $tz): array
    {
        $today = CarbonImmutable::now($tz)->startOfDay();
        [$from, $to] = [$today->subDay()->utc(), $today->utc()];
        $rows = Order::whereNotIn('status', Order::LOST)->where('placed_at', '>=', $from)->where('placed_at', '<', $to)->groupBy('currency')->selectRaw('currency, COUNT(*) as n, SUM(total) as total')->orderByDesc('n')->toBase()->get();
        $start = $today->subDays(self::USUAL + 1)->utc();
        $first = Order::min('placed_at');
        $usual = $first !== null && CarbonImmutable::parse($first, 'UTC')->lte($start)
            ? (int) round(Order::whereNotIn('status', Order::LOST)->where('placed_at', '>=', $start)->where('placed_at', '<', $from)->count() / self::USUAL) : null;

        return ['orders' => (int) $rows->sum('n'), 'sales' => $rows->map(fn ($r) => $r->currency.' '.number_format((float) $r->total, fmod((float) $r->total, 1) ? 2 : 0))->all(), 'usual' => $usual];
    }

    /** The most urgent first. @return list<array{text: string, link: string}> */
    private static function todo(Tenant $tenant): array
    {
        $many = fn (int $n, string $one, ?string $more = null) => $n.' '.($n === 1 ? $one : ($more ?? "{$one}s"));
        $today = CarbonImmutable::now($tenant->timezone);
        $broken = Trouble::broken();
        $overdue = Features::on('stockreturns', $tenant) ? app(Sending::class)->overdue()->count() : 0;
        $stock = Stock::runningOut();
        $waiting = Approval::open()->count();
        $high = Approval::open()->where('risk', '>=', 3)->count();
        $enquiries = Enquiry::where('status', 'new')->count();
        $messages = SocialMessage::where('status', 'open')->count();
        $tasks = Task::where('status', 'open')->where('due_on', '<=', $today->toDateString())->count();
        $posts = ContentItem::where('status', 'scheduled')->where('scheduled_at', '>=', now())->where('scheduled_at', '<', $today->endOfDay()->utc())->count();
        $list = [
            ...$broken->take(2)->map(fn ($b) => ["Connect {$b['name']} again. Nothing new comes in until then.", "/connect/{$b['provider']}"])->all(),
            ...array_map(fn ($u) => $u['good'] ? null : [$u['text'], $u['link']], Unusual::find()),
            $overdue ? [$many($overdue, 'order').' should have been sent already.', '/analytics/sending'] : null,
            $stock ? [mb_strimwidth($stock[0]['title'], 0, 80, '…').(count($stock) > 1 ? ' and '.(count($stock) - 1).' more' : '').(count($stock) > 1 ? ' run' : ' runs').' out soon.', '/products/restock'] : null,
            $waiting ? [$many($waiting, 'thing waits', 'things wait').' for your decision'.($high ? ", {$high} with high risk." : '.'), '/approvals'] : null,
            $enquiries ? ['Answer '.$many($enquiries, 'new enquiry', 'new enquiries').'.', '/leads/enquiries'] : null,
            $messages ? ['Answer '.$many($messages, 'comment or message', 'comments and messages').'.', '/campaigns/inbox'] : null,
            $tasks ? [$many($tasks, 'task is', 'tasks are').' due.', '/tasks'] : null,
            $posts ? [$many($posts, 'post goes', 'posts go').' out today.', '/studio/calendar'] : null,
        ];

        return array_map(fn ($i) => ['text' => $i[0], 'link' => $i[1]], array_slice(array_values(array_filter($list)), 0, self::MOST));
    }
}
