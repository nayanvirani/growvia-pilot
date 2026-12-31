<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Billing\PlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AutomationController extends Controller
{
    public function __construct(private WorkflowEngine $engine, private TenantContext $context, private PlanLimits $limits) {}

    public function index()
    {
        $mine = Workflow::withCount('runs')->latest('id')->get();
        $templates = array_diff_key(WorkflowEngine::TEMPLATES, array_filter(WorkflowEngine::TEMPLATES, fn ($t) => $mine->contains('name', $t['name'])));

        return ['workflows' => $mine, 'templates' => array_map(fn ($key, $t) => ['key' => $key, 'name' => $t['name'], 'about' => $t['about']], array_keys($templates), $templates)];
    }

    public function show(Workflow $workflow)
    {
        return $workflow;
    }

    public function useTemplate(string $key)
    {
        $t = WorkflowEngine::TEMPLATES[$key] ?? abort(404);
        $workflow = $this->create(['name' => $t['name'], 'trigger' => $t['trigger'], 'trigger_config' => $t['trigger_config'] ?? null, 'steps' => $t['steps'], 'status' => 'active']);

        return response()->json($workflow, 201);
    }

    /** Turns a sentence into steps to look at. Nothing is saved yet. */
    public function draft(Request $request, AiRouter $ai, Prompts $prompts)
    {
        $sentence = $request->validate(['sentence' => 'required|string|min:5|max:500'])['sentence'];
        $d = $ai->run($prompts->automation($sentence, WorkflowEngine::TRIGGERS, WorkflowEngine::ACTIONS, WorkflowEngine::FIELDS))->data;
        $steps = [];
        if (in_array($d['condition_field'], WorkflowEngine::FIELDS, true) && in_array($d['condition_operator'], WorkflowEngine::OPERATORS, true)) {
            $steps[] = ['type' => 'condition', 'field' => $d['condition_field'], 'operator' => $d['condition_operator'], 'value' => $d['condition_value']];
        }
        foreach (array_slice($d['actions'], 0, 8) as $a) {
            if (in_array($a['action'], WorkflowEngine::ACTIONS, true)) {
                $steps[] = ['type' => 'action', 'action' => $a['action'], 'text' => $a['text']];
            }
        }
        if (! in_array($d['trigger'], WorkflowEngine::TRIGGERS, true) || ! array_filter($steps, fn ($s) => $s['type'] === 'action')) {
            throw new UserError('I could not build that. Say when it should happen and what to do, or choose the steps below.');
        }

        return ['name' => Str::limit($d['name'], 100, ''), 'trigger' => $d['trigger'], 'steps' => $steps, 'daily_limit' => 50, 'trigger_config' => $d['trigger'] === 'schedule' ? ['frequency' => $d['frequency'] === 'weekly' ? 'weekly' : 'daily', 'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $d['time']) ? $d['time'] : '09:00', 'weekday' => max(0, min(6, $d['weekday']))] : null];
    }

    public function save(Request $request, ?Workflow $workflow = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'trigger' => ['required', Rule::in(WorkflowEngine::TRIGGERS)], 'daily_limit' => 'required|integer|between:1,500', 'status' => 'required|in:active,paused',
            'trigger_config' => 'nullable|array:frequency,time,weekday', 'trigger_config.frequency' => 'required_if:trigger,schedule|in:daily,weekly', 'trigger_config.time' => 'required_if:trigger,schedule|date_format:H:i', 'trigger_config.weekday' => 'nullable|integer|between:0,6',
            ...self::steps(),
        ]);
        if (! $workflow?->exists) {
            return response()->json($this->create($data), 201);
        }
        $workflow->update($data + ['next_run_at' => $this->next($data)]);
        Audit::log('automation.saved', $workflow->name);

        return $workflow;
    }

    /** Shows what the steps on screen would do with the newest real event. Nothing is saved, written or sent. */
    public function test(Request $request)
    {
        $data = $request->validate(['trigger' => ['required', Rule::in(WorkflowEngine::TRIGGERS)], 'product_id' => 'nullable|integer'] + self::steps());
        $context = isset($data['product_id']) ? WorkflowEngine::about(Product::findOrFail($data['product_id'])) : $this->engine->example($data['trigger']);

        return ['with' => $context['title'] ?? $context['company'] ?? (isset($context['order_id']) ? "Order {$context['total']} {$context['currency']}" : null), 'steps' => $this->engine->preview($data['steps'], $context)];
    }

    private static function steps(): array
    {
        return [
            'steps' => 'required|array|min:1|max:20', 'steps.*.type' => 'required|in:condition,action,delay',
            'steps.*.field' => ['required_if:steps.*.type,condition', Rule::in(WorkflowEngine::FIELDS)], 'steps.*.operator' => ['required_if:steps.*.type,condition', Rule::in(WorkflowEngine::OPERATORS)], 'steps.*.value' => 'required_if:steps.*.type,condition|max:200',
            'steps.*.minutes' => 'required_if:steps.*.type,delay|integer|between:1,43200',
            'steps.*.action' => ['required_if:steps.*.type,action', Rule::in(WorkflowEngine::ACTIONS)], 'steps.*.text' => 'nullable|string|max:1000', 'steps.*.content_type' => ['nullable', Rule::in(array_keys(Prompts::CONTENT_TYPES))],
            'steps.*.due_in' => 'nullable|integer|between:0,365',
        ];
    }

    public function status(Request $request, Workflow $workflow)
    {
        $status = $request->validate(['status' => 'required|in:active,paused'])['status'];
        $workflow->update(['status' => $status, 'next_run_at' => $this->next($workflow->toArray())]);
        if ($status === 'active') {
            $this->engine->resume($workflow);
        }
        Audit::log("automation.{$status}", $workflow->name);

        return $workflow;
    }

    public function run(Request $request, Workflow $workflow)
    {
        $id = $request->validate(['product_id' => 'nullable|integer'])['product_id'] ?? null;
        $p = $id ? Product::findOrFail($id) : null;
        $run = $this->engine->start($workflow, WorkflowEngine::about($p), 'manual:'.Str::uuid());

        return response()->json($run ?? throw new UserError('The daily limit of this automation is reached.'), 202);
    }

    public function runs()
    {
        return WorkflowRun::with('workflow:id,name')->latest('id')->simplePaginate(30, ['id', 'workflow_id', 'status', 'log', 'error', 'created_at', 'finished_at']);
    }

    public function retry(WorkflowRun $run)
    {
        $this->engine->retry($run);

        return response()->noContent();
    }

    public function destroy(Workflow $workflow)
    {
        $workflow->delete();
        Audit::log('automation.deleted', $workflow->name);

        return response()->noContent();
    }

    private function create(array $data): Workflow
    {
        $workflow = $this->limits->within('workflows', fn () => Workflow::create($data + ['next_run_at' => $this->next($data)]));
        Audit::log('automation.saved', $workflow->name);

        return $workflow;
    }

    private function next(array $data): mixed
    {
        return $data['trigger'] === 'schedule' ? WorkflowEngine::nextRun($data['trigger_config'] ?? [], $this->context->tenant()->timezone) : null;
    }
}
