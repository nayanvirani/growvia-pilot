<?php

namespace App\Workflows;

use App\Agent\Specialists;
use App\Ai\AiException;
use App\Ai\Prompts;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Billing\Billing;
use App\Catalog\Prices;
use App\Contacts\Returning;
use App\Guard\Rules;
use App\Jobs\RunWorkflow;
use App\Leads\Crm;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Task;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Reports\Metrics;
use App\Reports\Unusual;
use App\Support\Audit;
use App\Support\Tags;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class WorkflowEngine
{
    public const TRIGGERS = ['manual', 'schedule', 'product.created', 'product.updated', 'product.low_stock', 'order.created', 'lead.status_changed', 'campaign.status_changed', 'lead.replied', 'campaign.ended', 'sales.dropped', 'hook'];

    /** None of these reach outside the workspace: ask_approval only queues a decision for a person. */
    public const ACTIONS = ['create_task', 'notify', 'draft_listing', 'draft_content', 'ask_approval', 'create_report', 'pause_posts', 'update_crm', 'start_research', 'add_tag'];

    public const OPERATORS = ['eq', 'neq', 'gt', 'lt', 'contains'];

    public const FIELDS = ['score', 'stock', 'price', 'title', 'total', 'status', 'company', 'country', 'sold_30', 'margin', 'change', 'category', 'group', 'consent', 'hour', 'weekday', 'tag'];

    private const NAMES = ['tag' => 'Tags', 'sold_30' => 'Sold in 30 days', 'margin' => 'Margin', 'change' => 'Drop in percent', 'total' => 'Order total', 'category' => 'Category', 'group' => 'Customer group', 'consent' => 'Agreed to e-mails', 'hour' => 'Hour of the day', 'weekday' => 'Day of the week'];

    /** Minutes until a step that broke down is tried again. After the last one a person is told. */
    private const AGAIN = [1, 5, 15];

    /** Read again for every question, because a wait may lie between. */
    private const FRESH = ['stock', 'price', 'score', 'title'];

    /** What another system may tell an automation. */
    public const TOLD = ['title', 'total', 'currency', 'status', 'company', 'country'];

    /** Ready-made automations. */
    public const TEMPLATES = [
        'new-products' => ['name' => 'Improve new products', 'about' => 'When a product is added and scores below 60, write a better listing and ask for approval', 'trigger' => 'product.created', 'steps' => [['type' => 'condition', 'field' => 'score', 'operator' => 'lt', 'value' => '60'], ['type' => 'action', 'action' => 'draft_listing'], ['type' => 'action', 'action' => 'ask_approval']]],
        'low-stock' => ['name' => 'Low stock follow-up', 'about' => 'When stock gets low, create a task to restock', 'trigger' => 'product.low_stock', 'steps' => [['type' => 'action', 'action' => 'create_task', 'text' => 'Restock {title}, {stock} left']]],
        'new-order' => ['name' => 'New order alert', 'about' => 'When an order arrives, show a notice', 'trigger' => 'order.created', 'steps' => [['type' => 'action', 'action' => 'notify', 'text' => 'New order: {total} {currency}']]],
        'qualified-lead' => ['name' => 'Good lead follow-up', 'about' => 'When a lead is approved, create a task', 'trigger' => 'lead.status_changed', 'steps' => [['type' => 'condition', 'field' => 'status', 'operator' => 'eq', 'value' => 'qualified'], ['type' => 'action', 'action' => 'create_task', 'text' => 'Write to {company}', 'due_in' => 1]]],
        'monday-report' => ['name' => 'Monday report', 'about' => 'Every Monday at 09:00, create the weekly report', 'trigger' => 'schedule', 'trigger_config' => ['frequency' => 'weekly', 'weekday' => 1, 'time' => '09:00'], 'steps' => [['type' => 'action', 'action' => 'create_report']]],
    ];

    public function __construct(private TenantContext $context, private Billing $billing, private Rules $guard) {}

    public function fire(string $trigger, array $context, string $key): void
    {
        $this->fireAll([[$trigger, $context, $key]]);
    }

    /** @param list<array{0: string, 1: array, 2: string, 3?: \Closure(Workflow): bool}> $events trigger, context, key that makes the event unique, and whether an automation wants it */
    public function fireAll(array $events): void
    {
        if (! $events) {
            return;
        }
        $workflows = Workflow::where('status', 'active')->whereIn('trigger', array_unique(array_column($events, 0)))->get()->groupBy('trigger');
        foreach ($workflows->isEmpty() ? [] : $events as $event) {
            [$trigger, $context, $key] = $event;
            foreach ($workflows[$trigger] ?? [] as $workflow) {
                if (! isset($event[3]) || $event[3]($workflow)) {
                    $this->start($workflow, $context, $key);
                }
            }
        }
    }

    public function start(Workflow $workflow, array $context, string $key): ?WorkflowRun
    {
        if (! $this->billing->current($this->context->tenant())->usable() || $this->guard->stopped()) {
            return null;
        }
        try {
            // One at a time per automation, so events that arrive together cannot pass the daily limit. The savepoint keeps a duplicate from breaking an outer transaction on PostgreSQL.
            $run = DB::transaction(function () use ($workflow, $context, $key) {
                Workflow::whereKey($workflow->id)->lockForUpdate()->first(['id']);

                return $workflow->runs()->where('created_at', '>=', now()->startOfDay())->count() >= $workflow->daily_limit ? null
                    : WorkflowRun::create(['workflow_id' => $workflow->id, 'event_key' => $key, 'context' => $context, 'steps' => $workflow->steps, 'log' => []]);
            });
        } catch (UniqueConstraintViolationException) {
            return null; // Same event delivered twice.
        }
        if ($run) {
            RunWorkflow::dispatch($run->id, $run->tenant_id)->afterCommit();
        }

        return $run;
    }

    public function run(WorkflowRun $run): void
    {
        if (! WorkflowRun::whereKey($run->id)->whereIn('status', ['queued', 'waiting'])->update(['status' => 'running', 'resume_at' => null])) {
            return;
        }
        $run->refresh()->load('workflow');
        while ($run->step < count($run->steps)) {
            if ($run->workflow->status === 'paused' && $run->workflow->trigger !== 'manual') {
                $run->update(['status' => 'waiting', 'resume_at' => null]);

                return;
            }
            if ($this->guard->stopped()) {
                $run->update(['status' => 'waiting', 'resume_at' => now()]); // Goes on at this step after the next start.

                return;
            }
            $step = $run->steps[$run->step];
            try {
                if ($step['type'] === 'question') {
                    $this->choose($run, $step);

                    continue;
                }
                [$outcome, $message, $patch] = $this->step($step, $run->context ?? []);
            } catch (AiException $e) {
                if ($e->retryAt) {
                    $run->update(['status' => 'waiting', 'resume_at' => $e->retryAt]);

                    return;
                }
                $this->failed($run, $step, $e);

                return;
            } catch (UserError $e) {
                $this->failed($run, $step, $e); // Trying again would not change it.

                return;
            } catch (\Throwable $e) {
                $this->later($run, $step, $e);

                return;
            }
            $run->update(['step' => $run->step + 1, 'tries' => 0, 'context' => $patch + ($run->context ?? []), 'log' => $this->append($run, $step, $outcome, $message)]);
            if ($outcome === 'stopped') {
                break;
            }
            if ($outcome === 'waiting') {
                $run->update(['status' => 'waiting', 'resume_at' => now()->addMinutes((int) $step['minutes'])]);

                return;
            }
        }
        $run->update(['status' => 'succeeded', 'finished_at' => now(), 'error' => null]);
    }

    /** The answer decides which steps come next. They take their place in the list, so waiting and trying again work as always. */
    private function choose(WorkflowRun $run, array $step): void
    {
        [$yes, $message] = $this->answer($step, $run->context ?? []);
        $steps = $run->steps;
        array_splice($steps, $run->step + 1, 0, $step[$yes ? 'yes' : 'no'] ?? []);
        $run->update(['steps' => $steps, 'step' => $run->step + 1, 'tries' => 0, 'log' => $this->append($run, $step, 'done', $message)]);
    }

    private function later(WorkflowRun $run, array $step, \Throwable $e): void
    {
        $minutes = self::AGAIN[$run->tries] ?? null;
        if ($minutes === null) {
            $this->failed($run, $step, $e);

            return;
        }
        report($e);
        $run->update(['status' => 'waiting', 'resume_at' => now()->addMinutes($minutes), 'tries' => $run->tries + 1, 'log' => $this->append($run, $step, 'retrying', 'Something went wrong on our side. It is tried again in '.$minutes.($minutes === 1 ? ' minute' : ' minutes').' ('.($run->tries + 1).' of '.count(self::AGAIN).')')]);
    }

    /** Continues from the step that failed; finished steps are not repeated. */
    public function retry(WorkflowRun $run): void
    {
        if (! WorkflowRun::whereKey($run->id)->where('status', 'failed')->update(['status' => 'queued', 'tries' => 0, 'error' => null, 'finished_at' => null])) {
            throw new UserError('Only failed runs can be tried again.');
        }
        RunWorkflow::dispatch($run->id, $run->tenant_id);
    }

    /** Runs that stopped with their automation continue when it is switched on again. */
    public function resume(Workflow $workflow): void
    {
        foreach ($workflow->runs()->where('status', 'waiting')->whereNull('resume_at')->get(['id', 'tenant_id']) as $run) {
            RunWorkflow::dispatch($run->id, $run->tenant_id);
        }
    }

    public static function nextRun(array $config, string $timezone): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $config['time'] ?? '09:00'));
        $next = CarbonImmutable::now($timezone)->setTime($hour, $minute);
        if (($config['frequency'] ?? 'daily') === 'weekly') {
            $next = $next->addDays(((int) ($config['weekday'] ?? 1) - $next->dayOfWeek + 7) % 7);

            return ($next->isPast() ? $next->addWeek() : $next)->utc();
        }

        return ($next->isPast() ? $next->addDay() : $next)->utc();
    }

    /** @return array{0: string, 1: string, 2: array} outcome, message, context changes */
    private function step(array $step, array $context): array
    {
        if ($step['type'] === 'delay') {
            return ['waiting', "Waits {$step['minutes']} minutes", []];
        }
        if ($step['type'] === 'condition') {
            return [...$this->condition($step, $context), []];
        }
        $text = $this->text($step, $context);
        switch ($step['action']) {
            case 'create_task':
                Task::create(['title' => mb_substr($text ?: 'Follow up', 0, 250), 'type' => 'automation', 'lead_id' => Lead::whereKey($context['lead_id'] ?? 0)->value('id'), 'due_on' => $this->due($step), 'link' => isset($context['product_id']) ? "/products/{$context['product_id']}" : (isset($context['lead_id']) ? "/leads/{$context['lead_id']}" : null)]);

                return ['done', 'Task created', []];
            case 'notify':
                Audit::alert($text ?: 'An automation ran', 'info', '/automations/runs');

                return ['done', 'Notice shown', []];
            case 'draft_listing':
                $this->assertMay('drafts');
                $item = app(Writer::class)->listing($this->product($context), $text ?: null);

                return ['done', 'Better listing written', ['content_item_id' => $item->id]];
            case 'draft_content':
                $this->assertMay('drafts');
                $item = app(Writer::class)->content($step['content_type'] ?? 'social_caption', null, $text ?: 'Introduce this product', isset($context['product_id']) ? $this->product($context) : null);

                return ['done', 'Draft written', ['content_item_id' => $item->id]];
            case 'ask_approval':
                $item = ContentItem::find($context['content_item_id'] ?? 0) ?? throw new UserError('There is no draft to approve. Add a step that writes one first.');

                return ['done', app(Approvals::class)->offer($item, 'Your automation wrote this.', ask: true) ? 'Approval requested' : 'Kept as a draft, because your rules say the AI never does this', []];
            case 'pause_posts':
                $approval = app(Approvals::class)->pausePosts($this->product($context), 'Your automation suggests this.');

                return ['done', $approval ? 'Asked you to pause the planned posts' : 'No post about this product is planned', []];
            case 'update_crm':
                $this->assertMay('crm');
                $lead = Lead::find($context['lead_id'] ?? 0) ?? throw new UserError('This step needs a company, but there is none.');
                $approval = app(Crm::class)->request($lead, null, 'Your automation suggests this.');

                return ['done', match (true) {
                    ! $approval => 'HubSpot already knows this company', $approval->status === 'pending' => 'Approval requested', default => 'Sent to HubSpot by your rules',
                }, []];
            case 'start_research':
                $this->assertMay('research');
                if (mb_strlen($text) < 5) {
                    throw new UserError('Write down what should be found out.');
                }
                $research = app(Specialists::class)->ask($text);

                return ['done', "Research done: {$research->title}", []];
            case 'add_tag':
                $to = $this->tagged($context) ?? throw new UserError('This step needs a company or a product, but there is none.');
                if ($text === '') {
                    throw new UserError('Write down the tag.');
                }

                return ['done', Tags::add($to, $text) ? "Tag added: {$text}" : 'The tag was there already, or there are too many', []];
            case 'create_report':
                app(Metrics::class)->weekly();

                return ['done', 'Report created', []];
        }
        throw new UserError('This step is not known.');
    }

    private function tagged(array $context): Lead|Product|null
    {
        return isset($context['lead_id']) ? Lead::find($context['lead_id']) : Product::find($context['product_id'] ?? 0);
    }

    private function assertMay(string $kind): void
    {
        if ($this->guard->may($kind) === 'never') {
            throw new UserError('Your rules say that the AI never does this. An owner or admin can change that under AI Agent, What it may do.');
        }
    }

    /** @return array{0: string, 1: string} */
    private function condition(array $step, array $context): array
    {
        [$pass, $message, $text] = $this->answer($step, $context);

        return [$pass ? 'done' : 'stopped', $text.($pass ? ', so it continues' : ', so nothing more to do')];
    }

    /** @return array{0: bool, 1: string, 2: string} the answer, in words for the log, and the value alone */
    private function answer(array $step, array $context): array
    {
        $actual = $this->value($step['field'], $context);
        $wanted = (string) $step['value'];
        if ($step['field'] === 'tag' && $actual !== null && in_array($step['operator'], ['eq', 'neq'], true)) {
            // One of several tags is enough.
            $has = in_array(mb_strtolower(trim($wanted)), array_map(mb_strtolower(...), explode(', ', $actual)), true);
            $actual = $has ? $wanted : ($actual === '' ? 'none' : $actual);
            $wanted = $has ? $wanted : trim($wanted);
        }
        $pass = $actual !== null && match ($step['operator']) {
            'eq' => is_numeric($actual) && is_numeric($wanted) ? (float) $actual === (float) $wanted : mb_strtolower((string) $actual) === mb_strtolower($wanted),
            'neq' => is_numeric($actual) && is_numeric($wanted) ? (float) $actual !== (float) $wanted : mb_strtolower((string) $actual) !== mb_strtolower($wanted),
            'gt' => is_numeric($actual) && (float) $actual > (float) $wanted,
            'lt' => is_numeric($actual) && (float) $actual < (float) $wanted,
            'contains' => mb_stripos((string) $actual, $wanted) !== false,
        };
        $text = (self::NAMES[$step['field']] ?? ucfirst($step['field'])).' is '.($actual ?? 'not known');

        return [$pass, $text.($pass ? ', so the answer is yes' : ', so the answer is no'), $text];
    }

    /** Figures are read at the moment of the question. They stay in the workspace: no text for an AI can contain the margin. */
    private function value(string $field, array $context): mixed
    {
        if (in_array($field, ['hour', 'weekday'], true)) {
            $now = now($this->context->tenant()->timezone);

            return $field === 'hour' ? $now->hour : $now->format('l');
        }
        if (in_array($field, ['group', 'consent'], true)) {
            $buyer = Order::whereKey($context['order_id'] ?? 0)->value('buyer');

            return match (true) {
                ! $buyer => null, $field === 'group' => app(Returning::class)->groupOf($buyer), default => Contact::where('buyer', $buyer)->where('status', 'subscribed')->exists() ? 'yes' : 'no',
            };
        }
        if ($field === 'tag') {
            return ($on = $this->tagged($context)) ? implode(', ', $on->tags ?? []) : null;
        }
        if ($field === 'category' && isset($context['order_id'])) {
            $o = Order::find($context['order_id'], ['id', 'store_id']);

            return $o ? (Product::where('store_id', $o->store_id)->whereIn('external_id', OrderItem::where('order_id', $o->id)->whereNotNull('product_ref')->select('product_ref'))->pluck('collections')->flatten()->filter()->unique()->implode(', ') ?: null) : null;
        }
        if (! in_array($field, [...self::FRESH, 'sold_30', 'margin', 'category'], true) || ! $product = Product::find($context['product_id'] ?? 0)) {
            return $context[$field] ?? null;
        }

        return match ($field) {
            'sold_30' => (int) OrderItem::sold()->where('orders.store_id', $product->store_id)->where('product_ref', $product->external_id)->where('placed_at', '>=', now()->subDays(30))->sum('quantity'),
            'margin' => $this->context->tenant()->pricing ? (Prices::check($product, Prices::rules($this->context->tenant()))['margin'] ?? null) : null,
            'category' => implode(', ', $product->collections ?? []) ?: null,
            default => $product->{$field},
        };
    }

    /**
     * Orders of the last 7 days against the 7 days before. Null when nothing can be said.
     *
     * @return array{change: int, sales: float, before: float, currency: string}|null
     */
    public static function drop(): ?array
    {
        if (! Unusual::current()) {
            return null;
        }
        $week = now()->subDays(7);
        $row = Order::where('placed_at', '>=', now()->subDays(14))->where('placed_at', '<=', now())->whereNotIn('status', Order::LOST)->groupBy('currency')
            ->selectRaw('currency, SUM(CASE WHEN placed_at >= ? THEN total ELSE 0 END) as sales, SUM(CASE WHEN placed_at < ? THEN total ELSE 0 END) as earlier, SUM(CASE WHEN placed_at < ? THEN 1 ELSE 0 END) as n', [$week, $week, $week])->toBase()->get()->sortByDesc('earlier')->first();
        if (! $row || $row->n < 5 || $row->earlier <= 0) {
            return null; // With only a few orders a drop is chance.
        }

        return ['change' => (int) round(100 * (1 - $row->sales / $row->earlier)), 'sales' => round((float) $row->sales, 2), 'before' => round((float) $row->earlier, 2), 'currency' => (string) $row->currency];
    }

    private function text(array $step, array $context): string
    {
        return trim(preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($context[$m[1]] ?? ''), (string) ($step['text'] ?? '')));
    }

    private function due(array $step): ?string
    {
        return is_numeric($step['due_in'] ?? null) ? now($this->context->tenant()->timezone)->addDays((int) $step['due_in'])->toDateString() : null;
    }

    /** The newest real event of this kind, to try an automation with. */
    public function example(string $trigger): array
    {
        return match (true) {
            $trigger === 'product.low_stock' => self::about(Product::whereNotNull('stock')->orderBy('stock')->first()),
            $trigger === 'sales.dropped' => self::drop() ?? [],
            str_starts_with($trigger, 'product.') => self::about(Product::latest('id')->first()),
            $trigger === 'order.created' => ($o = Order::latest('id')->first()) ? ['order_id' => $o->id, 'total' => $o->total, 'currency' => $o->currency, 'status' => $o->status, 'country' => $o->country] : [],
            in_array($trigger, ['lead.status_changed', 'lead.replied'], true) => ($l = Lead::where('status', '!=', 'suppressed')->latest('updated_at')->first()) ? ['lead_id' => $l->id, 'company' => $l->company, 'country' => $l->country, 'status' => $l->status, 'score' => $l->fit_score] : [],
            in_array($trigger, ['campaign.status_changed', 'campaign.ended'], true) => ($c = Campaign::latest('id')->first()) ? ['campaign_id' => $c->id, 'title' => $c->name, 'status' => $c->status] : [],
            default => [],
        };
    }

    /** What automations know about a product. */
    public static function about(?Product $p): array
    {
        return $p ? ['product_id' => $p->id, 'title' => $p->title, 'price' => $p->price, 'stock' => $p->stock, 'score' => $p->score] : [];
    }

    /**
     * Says what every step would do. Writes nothing and uses no AI.
     *
     * @return list<array{path: string, outcome: string, message: string}>
     */
    public function preview(array $steps, array $context): array
    {
        $out = [];
        $drafted = false;
        $next = self::paths($steps, '');
        while ($next) {
            [$path, $step] = array_shift($next);
            if ($step['type'] === 'question') {
                [$yes, $message] = $this->answer($step, $context);
                $out[] = ['path' => $path, 'outcome' => $yes ? 'yes' : 'no', 'message' => $message];
                $next = [...self::paths($step[$yes ? 'yes' : 'no'] ?? [], $path.($yes ? '.yes.' : '.no.')), ...$next];

                continue;
            }
            $text = $this->text($step, $context);
            $empty = preg_match_all('/\{(\w+)\}/', (string) ($step['text'] ?? ''), $m) ? array_values(array_filter(array_unique($m[1]), fn ($k) => ($context[$k] ?? '') === '')) : [];
            $say = $text === '' ? '' : ": \"{$text}\"";
            [$outcome, $message] = match ($step['type']) {
                'delay' => ['done', "Would wait {$step['minutes']} minutes"],
                'condition' => $this->condition($step, $context),
                default => match ($step['action']) {
                    'create_task' => ['done', 'Would create a task'.($say ?: ': "Follow up"').(($due = $this->due($step)) ? ', due '.CarbonImmutable::parse($due)->format('j M Y') : '')],
                    'notify' => ['done', 'Would show a notice'.($say ?: ': "An automation ran"')],
                    'draft_listing' => isset($context['product_id']) ? ['done', "Would write a better listing for {$context['title']}. Uses 1 AI credit"] : ['failed', 'This step needs a product, but there is none'],
                    'draft_content' => ['done', 'Would write a text'.($say ?: (isset($context['title']) ? " about {$context['title']}" : '')).'. Uses '.(($n = Prompts::CREDITS[$step['content_type'] ?? ''] ?? 1) === 1 ? '1 AI credit' : "{$n} AI credits")],
                    'start_research' => $text === '' ? ['failed', 'Write down what should be found out'] : ['done', "Would research: \"{$text}\". Uses 1 AI credit"],
                    'add_tag' => match (true) {
                        ! isset($context['lead_id']) && ! isset($context['product_id']) => ['failed', 'This step needs a company or a product, but there is none'], $text === '' => ['failed', 'Write down the tag'], default => ['done', "Would add the tag \"{$text}\""],
                    },
                    'pause_posts' => isset($context['product_id']) ? ['done', "Would ask you to pause planned posts about {$context['title']}"] : ['failed', 'This step needs a product, but there is none'],
                    'ask_approval' => $drafted ? ['done', 'Would ask you for approval'] : ['failed', 'There is no draft to approve. Add a step that writes one first'],
                    'update_crm' => isset($context['lead_id']) ? ['done', "Would ask to send {$context['company']} to HubSpot"] : ['failed', 'This step needs a company, but there is none'],
                    'create_report' => ['done', 'Would create the weekly report'],
                },
            };
            if ($empty && $outcome === 'done') {
                $message .= '. Not known here, so left empty: '.implode(', ', $empty);
            }
            $drafted = $drafted || ($outcome === 'done' && in_array($step['action'] ?? '', ['draft_listing', 'draft_content'], true));
            $out[] = compact('path', 'outcome', 'message');
            if ($outcome !== 'done') {
                break;
            }
        }

        return $out;
    }

    private static function paths(array $steps, string $before): array
    {
        return array_map(fn ($s, $i) => [$before.$i, $s], $steps, array_keys($steps));
    }

    private function product(array $context): Product
    {
        return Product::find($context['product_id'] ?? 0) ?? throw new UserError('This step needs a product, but there is none.');
    }

    /** The worker was stopped in the middle of a step. Steps before it are done and are not repeated. */
    public function interrupted(int $id): void
    {
        if ($run = WorkflowRun::with('workflow')->whereIn('status', ['queued', 'running'])->find($id)) {
            $this->failed($run, $run->steps[$run->step] ?? ['type' => 'action'], new UserError('It was interrupted. Check whether the last step was done, then try again.'));
        }
    }

    private function failed(WorkflowRun $run, array $step, \Throwable $e): void
    {
        $known = $e instanceof UserError;
        $message = $known ? $e->getMessage() : 'Something went wrong on our side.';
        $run->update(['status' => 'failed', 'error' => $message, 'finished_at' => now(), 'log' => $this->append($run, $step, 'failed', $message)]);
        Audit::alert("\"{$run->workflow->name}\" stopped: {$message}", 'error', '/automations/runs');
        if (! $known) {
            report($e);
        }
    }

    private function append(WorkflowRun $run, array $step, string $outcome, string $message): array
    {
        return [...($run->log ?? []), ['name' => $step['action'] ?? $step['type'], 'outcome' => $outcome, 'message' => $message, 'at' => now()->toIso8601String()]];
    }
}
