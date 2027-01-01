<?php

namespace App\Workflows;

use App\Ai\AiException;
use App\Ai\Writer;
use App\Approvals\Approvals;
use App\Billing\Billing;
use App\Guard\Rules;
use App\Jobs\RunWorkflow;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Task;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Reports\Metrics;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class WorkflowEngine
{
    public const TRIGGERS = ['manual', 'schedule', 'product.created', 'product.updated', 'product.low_stock', 'order.created', 'lead.status_changed', 'campaign.status_changed'];

    /** None of these reach outside the workspace: ask_approval only queues a decision for a person. */
    public const ACTIONS = ['create_task', 'notify', 'draft_listing', 'draft_content', 'ask_approval', 'create_report'];

    public const OPERATORS = ['eq', 'neq', 'gt', 'lt', 'contains'];

    public const FIELDS = ['score', 'stock', 'price', 'title', 'total', 'status', 'company', 'country'];

    /** Ready-made automations. */
    public const TEMPLATES = [
        'new-products' => ['name' => 'Improve new products', 'about' => 'When a product is added and scores below 60, write a better listing and ask for approval', 'trigger' => 'product.created', 'steps' => [['type' => 'condition', 'field' => 'score', 'operator' => 'lt', 'value' => '60'], ['type' => 'action', 'action' => 'draft_listing'], ['type' => 'action', 'action' => 'ask_approval']]],
        'low-stock' => ['name' => 'Low stock follow-up', 'about' => 'When stock gets low, create a task to restock', 'trigger' => 'product.low_stock', 'steps' => [['type' => 'action', 'action' => 'create_task', 'text' => 'Restock {title}, {stock} left']]],
        'new-order' => ['name' => 'New order alert', 'about' => 'When an order arrives, show a notice', 'trigger' => 'order.created', 'steps' => [['type' => 'action', 'action' => 'notify', 'text' => 'New order: {total} {currency}']]],
        'qualified-lead' => ['name' => 'Good lead follow-up', 'about' => 'When a lead is marked as qualified, create a task', 'trigger' => 'lead.status_changed', 'steps' => [['type' => 'condition', 'field' => 'status', 'operator' => 'eq', 'value' => 'qualified'], ['type' => 'action', 'action' => 'create_task', 'text' => 'Write to {company}', 'due_in' => 1]]],
        'monday-report' => ['name' => 'Monday report', 'about' => 'Every Monday at 09:00, create the weekly report', 'trigger' => 'schedule', 'trigger_config' => ['frequency' => 'weekly', 'weekday' => 1, 'time' => '09:00'], 'steps' => [['type' => 'action', 'action' => 'create_report']]],
    ];

    public function __construct(private TenantContext $context, private Billing $billing, private Rules $guard) {}

    public function fire(string $trigger, array $context, string $key): void
    {
        $this->fireAll([[$trigger, $context, $key]]);
    }

    /** @param list<array{0: string, 1: array, 2: string}> $events trigger, context, key that makes the event unique */
    public function fireAll(array $events): void
    {
        if (! $events) {
            return;
        }
        $workflows = Workflow::where('status', 'active')->whereIn('trigger', array_unique(array_column($events, 0)))->get()->groupBy('trigger');
        foreach ($workflows->isEmpty() ? [] : $events as [$trigger, $context, $key]) {
            foreach ($workflows[$trigger] ?? [] as $workflow) {
                $this->start($workflow, $context, $key);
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
                [$outcome, $message, $patch] = $this->step($step, $run->context ?? []);
            } catch (AiException $e) {
                if ($e->retryAt) {
                    $run->update(['status' => 'waiting', 'resume_at' => $e->retryAt]);

                    return;
                }
                $this->failed($run, $step, $e);

                return;
            } catch (\Throwable $e) {
                $this->failed($run, $step, $e);

                return;
            }
            $run->update(['step' => $run->step + 1, 'context' => $patch + ($run->context ?? []), 'log' => $this->append($run, $step, $outcome, $message)]);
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

    /** Continues from the step that failed; finished steps are not repeated. */
    public function retry(WorkflowRun $run): void
    {
        if (! WorkflowRun::whereKey($run->id)->where('status', 'failed')->update(['status' => 'queued', 'error' => null, 'finished_at' => null])) {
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
                $item = app(Writer::class)->listing($this->product($context));

                return ['done', 'Better listing written', ['content_item_id' => $item->id]];
            case 'draft_content':
                $this->assertMay('drafts');
                $item = app(Writer::class)->content($step['content_type'] ?? 'social_caption', null, $text ?: 'Introduce this product', isset($context['product_id']) ? $this->product($context) : null);

                return ['done', 'Draft written', ['content_item_id' => $item->id]];
            case 'ask_approval':
                $item = ContentItem::find($context['content_item_id'] ?? 0) ?? throw new UserError('There is no draft to approve. Add a step that writes one first.');

                return ['done', app(Approvals::class)->offer($item, 'Your automation wrote this.', ask: true) ? 'Approval requested' : 'Kept as a draft, because your rules say the AI never does this', []];
            case 'create_report':
                app(Metrics::class)->weekly();

                return ['done', 'Report created', []];
        }
        throw new UserError('This step is not known.');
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
        $actual = $context[$step['field']] ?? null;
        $pass = $actual !== null && match ($step['operator']) {
            'eq' => mb_strtolower((string) $actual) === mb_strtolower((string) $step['value']),
            'neq' => mb_strtolower((string) $actual) !== mb_strtolower((string) $step['value']),
            'gt' => is_numeric($actual) && (float) $actual > (float) $step['value'],
            'lt' => is_numeric($actual) && (float) $actual < (float) $step['value'],
            'contains' => mb_stripos((string) $actual, (string) $step['value']) !== false,
        };

        return [$pass ? 'done' : 'stopped', ucfirst($step['field']).' is '.($actual ?? 'not known').($pass ? ', so it continues' : ', so nothing more to do')];
    }

    private function text(array $step, array $context): string
    {
        return preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($context[$m[1]] ?? ''), (string) ($step['text'] ?? ''));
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
            str_starts_with($trigger, 'product.') => self::about(Product::latest('id')->first()),
            $trigger === 'order.created' => ($o = Order::latest('id')->first()) ? ['order_id' => $o->id, 'total' => $o->total, 'currency' => $o->currency, 'status' => $o->status] : [],
            $trigger === 'lead.status_changed' => ($l = Lead::where('status', '!=', 'suppressed')->latest('updated_at')->first()) ? ['lead_id' => $l->id, 'company' => $l->company, 'country' => $l->country, 'status' => $l->status, 'score' => $l->fit_score] : [],
            $trigger === 'campaign.status_changed' => ($c = Campaign::latest('id')->first()) ? ['campaign_id' => $c->id, 'title' => $c->name, 'status' => $c->status] : [],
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
     * @return list<array{outcome: string, message: string}>
     */
    public function preview(array $steps, array $context): array
    {
        $out = [];
        $drafted = false;
        foreach ($steps as $step) {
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
                    'draft_content' => ['done', 'Would write a text'.($say ?: (isset($context['title']) ? " about {$context['title']}" : '')).'. Uses 1 AI credit'],
                    'ask_approval' => $drafted ? ['done', 'Would ask you for approval'] : ['failed', 'There is no draft to approve. Add a step that writes one first'],
                    'create_report' => ['done', 'Would create the weekly report'],
                },
            };
            if ($empty && $outcome === 'done') {
                $message .= '. Not known here, so left empty: '.implode(', ', $empty);
            }
            $drafted = $drafted || ($outcome === 'done' && in_array($step['action'] ?? '', ['draft_listing', 'draft_content'], true));
            $out[] = compact('outcome', 'message');
            if ($outcome !== 'done') {
                break;
            }
        }

        return $out;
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
