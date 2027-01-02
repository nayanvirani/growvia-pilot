<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Team;
use App\Growth\Adviser;
use App\Growth\Commands;
use App\Growth\Documents;
use App\Growth\Figures;
use App\Growth\Growth;
use App\Growth\Knowledge;
use App\Growth\Planner;
use App\Http\Controllers\Controller;
use App\Models\BrandProfile;
use App\Models\Question;
use App\Models\ShopFact;
use App\Models\Store;
use App\Models\WeekPlan;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The dashboard, the plan for a week, questions about the shop, the AI team and what it knows. */
class GrowthController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function index(Request $request, Growth $growth)
    {
        $f = $request->validate(['days' => 'nullable|in:7,30,91', 'shop' => 'nullable|integer']);

        return $growth->overview($this->context->tenant(), (int) ($f['days'] ?? 30), isset($f['shop']) ? Store::findOrFail($f['shop'])->id : null);
    }

    public function briefing(Request $request, Growth $growth)
    {
        return $growth->look($this->context->tenant(), (int) $request->validate(['days' => 'required|in:7,30'])['days']);
    }

    public function goals(Request $request, Growth $growth)
    {
        $data = $request->validate(['sales' => 'nullable|numeric|between:1,1000000000000', 'currency' => 'required_with:sales|nullable|string|size:3|alpha', 'leads' => 'nullable|integer|between:1,100000', 'listings' => 'nullable|integer|between:1,1000000']);
        $goals = array_filter($data, fn ($v) => $v !== null);
        $tenant = $this->context->tenant();
        $tenant->update(['goals' => $goals ? array_map(fn ($v) => is_numeric($v) ? $v + 0 : strtoupper($v), $goals) : null]);
        Audit::log('goals.changed');

        return $growth->goals($tenant);
    }

    public function team(Team $team)
    {
        return $team->show($this->context->tenant());
    }

    /* ---------- plan for a week ---------- */

    public function week(Planner $planner)
    {
        return $planner->show();
    }

    public function month(Planner $planner)
    {
        return $planner->month();
    }

    public function plan(Planner $planner)
    {
        $planner->make();

        return response()->json($planner->show(), 201);
    }

    public function start(Planner $planner, WeekPlan $week, ?int $step = null)
    {
        $planner->start($week, $step);

        return $planner->show();
    }

    public function done(Planner $planner, WeekPlan $week, int $step)
    {
        $planner->done($week, $step);

        return $planner->show();
    }

    /* ---------- questions ---------- */

    public function questions()
    {
        return ['items' => Question::with('user:id,name')->latest('id')->limit(20)->get(), 'missing' => Figures::missing()];
    }

    public function ask(Request $request, Adviser $adviser)
    {
        return response()->json($adviser->ask($request->validate(['question' => 'required|string|min:5|max:500'])['question']), 201);
    }

    /** Spoken or typed orders such as “pause the festive ad”. What stays over is a question. */
    public function command(Request $request, Commands $commands)
    {
        $found = $commands->find($request->validate(['question' => 'required|string|min:5|max:500'])['question'], $request->user()->id);

        return ['approval' => $found['approval']?->id] + $found;
    }

    public function forget(Question $question)
    {
        $question->delete();

        return response()->noContent();
    }

    /* ---------- knowledge ---------- */

    public function knowledge()
    {
        return [
            'topics' => array_map(fn ($key, $t) => ['key' => $key, 'name' => $t[0], 'question' => $t[1]], array_keys(Knowledge::TOPICS), Knowledge::TOPICS),
            'facts' => ShopFact::with('product:id,title')->latest('id')->limit(300)->get(), 'never' => BrandProfile::first()->banned_phrases ?? [], 'old' => Knowledge::old(),
        ];
    }

    public function saveFact(Request $request, Knowledge $knowledge, ?ShopFact $fact = null)
    {
        $data = $request->validate(['topic' => ['required', Rule::in(array_keys(Knowledge::TOPICS))], 'text' => 'required|string|min:2|max:600', 'kind' => ['sometimes', Rule::in(Knowledge::KINDS)], 'good_until' => 'sometimes|nullable|date|after_or_equal:yesterday']);
        $knowledge->save($data['topic'], $data['text'], $fact?->exists ? $fact : null, array_diff_key($data, ['topic' => 1, 'text' => 1]));

        return $this->knowledge();
    }

    public function deleteFact(ShopFact $fact)
    {
        $fact->delete();
        Audit::log('fact.deleted', Knowledge::TOPICS[$fact->topic][0]);

        return $this->knowledge();
    }

    public function read(Request $request, Knowledge $knowledge)
    {
        $request->validate(['file' => 'required_without:text|nullable|file|max:2048|extensions:txt,md,docx,pdf', 'text' => 'required_without:file|nullable|string|max:20000'], ['file.extensions' => 'Use a PDF, a Word file (.docx) or a text file. For a PDF, copy its text and paste it.']);
        $file = $request->file('file');
        $added = $knowledge->read($file ? Documents::text($file) : $request->string('text')->value(), $file ? mb_substr($file->getClientOriginalName(), 0, 200) : 'Pasted text');

        return ['added' => $added] + $this->knowledge();
    }
}
