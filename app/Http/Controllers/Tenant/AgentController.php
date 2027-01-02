<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Agent;
use App\Agent\Team;
use App\Billing\PlanLimits;
use App\Guard\Rules;
use App\Http\Controllers\Controller;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Platform\Features;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

class AgentController extends Controller
{
    public function __construct(private Agent $agent, private TenantContext $context) {}

    public function index(PlanLimits $limits)
    {
        return [
            'enabled' => (bool) config('growvia.agent.enabled'), 'may_work_alone' => Features::on('alone', $this->context->tenant()), 'rules' => Agent::rules($this->context->tenant()), 'next_at' => $this->context->tenant()->agent_next_at,
            'credits' => ['used' => $this->agent->used(), 'left' => $limits->left('ai_credits'), 'plan' => $limits->limit('ai_credits')],
            'runs' => AgentRun::where('status', '!=', 'draft')->latest('id')->limit(8)->get(['id', 'kind', 'title', 'status', 'steps', 'created_at', 'finished_at']),
            'waiting' => Approval::whereIn('status', ['pending', 'waiting'])->selectRaw('status, action_type, needs, COUNT(*) as n')->groupBy('status', 'action_type', 'needs')->toBase()->get(),
        ];
    }

    public function setup(Request $request)
    {
        $data = $request->validate(['url' => 'nullable|string|max:255', 'about' => 'nullable|string|max:500']);

        return response()->json($this->agent->setup($data), 201);
    }

    public function why()
    {
        return response()->json($this->agent->why()->only('id'), 201);
    }

    public function plan(Request $request)
    {
        return response()->json($this->agent->plan($request->validate(['goal' => 'required|string|min:5|max:500'])['goal']), 201);
    }

    public function show(AgentRun $run)
    {
        // Facts to confirm before the matching drafts can be approved together.
        $doubts = $run->status !== 'done' ? [] : Approval::with('contentItem:id,title,questions')->where('status', 'pending')->whereIn('content_item_id', ContentItem::where('agent_run_id', $run->id)->whereNotNull('questions')->select('id'))->limit(20)->get(['id', 'content_item_id'])
            ->filter(fn ($a) => $a->contentItem->openQuestions())->map(fn ($a) => ['approval_id' => $a->id] + $a->contentItem->only(['id', 'title', 'questions']))->values();

        return ['steps' => array_map(fn ($s) => $s + ['agent' => Team::who($s['key'])], $run->steps), 'result' => $run->state['result'] ?? null] + $run->only(['id', 'kind', 'title', 'goal', 'status', 'started_at', 'finished_at']) + [
            'question' => $run->state['question'] ?? null, 'resume_at' => $run->state['resume_at'] ?? null, 'spent' => $this->agent->spent($run)['credits'], 'doubts' => $doubts, 'products' => Product::count(),
            'pending' => Approval::where('status', 'pending')->whereIn('content_item_id', ContentItem::where('agent_run_id', $run->id)->select('id'))->count(),
        ];
    }

    public function begin(Request $request, AgentRun $run)
    {
        $this->agent->begin($run, $request->validate(['answer' => 'nullable|string|max:500'])['answer'] ?? null);

        return $this->show($run->refresh());
    }

    public function control(AgentRun $run, string $action)
    {
        match ($action) {
            'pause' => $this->agent->pause($run), 'resume' => $this->agent->resume($run), 'stop' => $this->agent->stop($run),
        };

        return $this->show($run->refresh());
    }

    public function retry(AgentRun $run, int $step)
    {
        $this->agent->retry($run, $step);

        return $this->show($run->refresh());
    }

    public function rules(Request $request)
    {
        $data = $request->validate([
            'mode' => 'required|in:prepare,autopost,suggest', 'schedule' => 'required|in:weekly,daily,manual', 'max_credits' => 'required|integer|between:0,100000',
            'sources' => 'required|array:shop,web,directory', 'sources.*' => 'boolean',
            'work' => 'sometimes|array:'.implode(',', array_keys(Rules::WORK)), 'work.*' => 'in:do,ask,never',
            'limits' => 'sometimes|array:'.implode(',', array_keys(Rules::LIMITS)), 'limits.price_change' => 'numeric|between:0,100', 'limits.ads_up' => 'numeric|between:0,100', 'limits.margin' => 'numeric|between:-100,90', 'limits.posts_day' => 'integer|between:1,50', 'limits.emails_week' => 'integer|between:1,14', 'limits.stock_min' => 'integer|between:0,100000',
            'limits.quiet_from' => 'nullable|date_format:H:i|required_with:limits.quiet_to', 'limits.quiet_to' => 'nullable|date_format:H:i|required_with:limits.quiet_from|different:limits.quiet_from',
        ]);
        $tenant = $this->context->tenant();
        $tenant->agent = $data + array_intersect_key(Agent::rules($tenant), ['work' => 1, 'limits' => 1]);
        $tenant->agent_next_at = $tenant->onboarded_at ? Agent::nextAt($tenant) : null;
        $tenant->save();
        Audit::log('agent.rules_changed', null, ['mode' => $data['mode'], 'schedule' => $data['schedule']] + array_map(fn ($v) => (string) $v, ($data['work'] ?? []) + array_filter($data['limits'] ?? [])));

        return $this->index(app(PlanLimits::class));
    }
}
