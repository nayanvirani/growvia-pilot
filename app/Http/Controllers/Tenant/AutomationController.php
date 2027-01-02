<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Billing\PlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\WorkflowVersion;
use App\Platform\Features;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\Brought;
use App\Workflows\Versions;
use App\Workflows\WorkflowEngine;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AutomationController extends Controller
{
    /** Questions inside questions. */
    private const DEEP = 3;

    public function __construct(private WorkflowEngine $engine, private TenantContext $context, private PlanLimits $limits) {}

    public function index()
    {
        $mine = Workflow::withCount('runs')->latest('id')->get();
        $templates = array_diff_key(WorkflowEngine::TEMPLATES, array_filter(WorkflowEngine::TEMPLATES, fn ($t) => $mine->contains('name', $t['name'])));

        $month = Brought::of($mine);

        return ['workflows' => $mine->map(fn ($w) => $w->toArray() + ['month' => $month[$w->id] ?? null]), 'days' => Brought::DAYS, 'templates' => array_map(fn ($key, $t) => ['key' => $key, 'name' => $t['name'], 'about' => $t['about']], array_keys($templates), $templates)];
    }

    public function show(Workflow $workflow)
    {
        $may = $this->context->can('workflows.manage');

        return $workflow->toArray() + ['versions' => Versions::of($workflow), 'address' => $may && $workflow->hook ? url("/webhooks/automation/{$workflow->id}/{$workflow->hook}") : null];
    }

    /** A new secret address. The old one stops working at once. */
    public function address(Workflow $workflow)
    {
        $workflow->update(['hook' => Str::random(40)]);
        Audit::log('automation.address', $workflow->name);

        return $this->show($workflow);
    }

    /** A version that learned from the “no” answers. It waits as a draft, and only the words of the writing steps are new. */
    public function better(Workflow $workflow, AiRouter $ai, Prompts $prompts)
    {
        $m = Brought::of(new Collection([$workflow]))[$workflow->id] ?? null;
        if (! $m || ! $m['better']) {
            throw new UserError('There is nothing to learn from right now. It needs a few “no” answers with a reason.');
        }
        $advice = trim($ai->run($prompts->better($workflow->name, $m['why']))->data['advice']);
        $workflow->refresh();
        Versions::draft($workflow, ['steps' => Brought::with($workflow->steps, mb_substr($advice, 0, 300))] + $workflow->toArray());
        Audit::log('automation.better', $workflow->name);

        return $this->show($workflow);
    }

    /** An earlier version as a draft, to look at before it is used. */
    public function restore(Workflow $workflow, int $version)
    {
        Versions::draft($workflow, WorkflowVersion::where('workflow_id', $workflow->id)->where('number', $version)->firstOrFail()->data);

        return $this->show($workflow);
    }

    public function dropDraft(Workflow $workflow)
    {
        $workflow->update(['draft' => null]);

        return $this->show($workflow);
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
            'trigger_config' => 'nullable|array:frequency,time,weekday,below,percent', 'trigger_config.frequency' => 'required_if:trigger,schedule|in:daily,weekly', 'trigger_config.time' => 'required_if:trigger,schedule|date_format:H:i', 'trigger_config.weekday' => 'nullable|integer|between:0,6',
            'trigger_config.below' => 'nullable|integer|between:1,100000', 'trigger_config.percent' => 'nullable|integer|between:5,90', 'as_draft' => 'sometimes|boolean',
        ]) + ['steps' => self::steps($request)];
        if ($data['trigger'] === 'hook' && ! Features::on('hooks', $this->context->tenant())) {
            throw new UserError('Starting an automation from outside is not part of your plan right now.');
        }
        $draft = $data['as_draft'] ?? false;
        unset($data['as_draft']);
        if (! $workflow?->exists) {
            return response()->json($this->create($data), 201);
        }
        if ($draft) {
            Versions::draft($workflow, $data);

            return $this->show($workflow);
        }
        Versions::use($workflow, $data + ['next_run_at' => $this->next($data)] + ($data['trigger'] === 'hook' && ! $workflow->hook ? ['hook' => Str::random(40)] : []));
        Audit::log('automation.saved', $workflow->name);

        return $this->show($workflow);
    }

    /** Shows what the steps on screen would do with the newest real event. Nothing is saved, written or sent. */
    public function test(Request $request)
    {
        $data = $request->validate(['trigger' => ['required', Rule::in(WorkflowEngine::TRIGGERS)], 'product_id' => 'nullable|integer']);
        $steps = self::steps($request);
        $context = isset($data['product_id']) ? WorkflowEngine::about(Product::findOrFail($data['product_id'])) : $this->engine->example($data['trigger']);

        return ['with' => $context['title'] ?? $context['company'] ?? (isset($context['order_id']) ? "Order {$context['total']} {$context['currency']}" : null), 'steps' => $this->engine->preview($steps, $context)];
    }

    /** Checks every step, also those behind the answers to a question, and keeps only what is known. */
    private static function steps(Request $request): array
    {
        $raw = $request->validate(['steps' => 'required|array|min:1|max:20'], ['steps.required' => 'Add at least one step.'])['steps'] ? $request->input('steps') : [];
        $flat = [];
        $open = function (mixed $steps, int $depth) use (&$open, &$flat) {
            if (! is_array($steps) || ! array_is_list($steps) || $depth > self::DEEP) {
                throw ValidationException::withMessages(['steps' => 'Put at most '.self::DEEP.' questions inside each other.']);
            }
            foreach ($steps as $s) {
                $flat[] = is_array($s) ? array_diff_key($s, ['yes' => 1, 'no' => 1]) : [];
                if (is_array($s) && ($s['type'] ?? '') === 'question') {
                    $open($s['yes'] ?? [], $depth + 1);
                    $open($s['no'] ?? [], $depth + 1);
                }
            }
        };
        $open($raw, 0);
        $clean = Validator::make(['steps' => $flat], [
            'steps' => 'max:30', 'steps.*.type' => 'required|in:condition,question,action,delay',
            'steps.*.field' => ['required_if:steps.*.type,condition,question', Rule::in(WorkflowEngine::FIELDS)], 'steps.*.operator' => ['required_if:steps.*.type,condition,question', Rule::in(WorkflowEngine::OPERATORS)], 'steps.*.value' => 'required_if:steps.*.type,condition,question|max:200',
            'steps.*.minutes' => 'required_if:steps.*.type,delay|integer|between:1,43200',
            'steps.*.action' => ['required_if:steps.*.type,action', Rule::in(WorkflowEngine::ACTIONS)], 'steps.*.text' => 'required_if:steps.*.action,start_research,add_tag|nullable|string|max:1000', 'steps.*.content_type' => ['nullable', Rule::in(array_keys(Prompts::CONTENT_TYPES))],
            'steps.*.due_in' => 'nullable|integer|between:0,365',
        ], ['steps.max' => 'An automation can have 30 steps.', 'steps.*.text.required_if' => 'Write down the question to research, or the tag.', 'steps.*.value.required_if' => 'A question needs a value to compare with.', 'steps.*.minutes.between' => 'A wait can last from 1 minute to 30 days.', 'steps.*.minutes.required_if' => 'Say how long to wait.'])->validate()['steps'];
        $i = 0;
        $close = function (array $steps) use (&$close, &$i, $clean) {
            $out = [];
            foreach ($steps as $s) {
                $step = $clean[$i++];
                $out[] = $step['type'] === 'question' ? $step + ['yes' => $close($s['yes'] ?? []), 'no' => $close($s['no'] ?? [])] : $step;
            }

            return $out;
        };

        return $close($raw);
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
        $workflow = $this->limits->within('workflows', fn () => Workflow::create($data + ['version' => 0, 'next_run_at' => $this->next($data), 'hook' => $data['trigger'] === 'hook' ? Str::random(40) : null]));
        Versions::keep($workflow);
        Audit::log('automation.saved', $workflow->name);

        return $workflow;
    }

    private function next(array $data): mixed
    {
        if ($data['trigger'] === 'sales.dropped') {
            return WorkflowEngine::nextRun(['time' => '08:00'], $this->context->tenant()->timezone);
        }

        return $data['trigger'] === 'schedule' ? WorkflowEngine::nextRun($data['trigger_config'] ?? [], $this->context->tenant()->timezone) : null;
    }
}
