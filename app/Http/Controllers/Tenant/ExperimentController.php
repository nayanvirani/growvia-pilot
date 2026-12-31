<?php

namespace App\Http\Controllers\Tenant;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Campaigns\Campaigns;
use App\Campaigns\Experiments;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Experiment;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExperimentController extends Controller
{
    public function __construct(private Experiments $experiments) {}

    public function index(Request $request)
    {
        $campaign = $request->validate(['campaign' => 'nullable|integer'])['campaign'] ?? null;
        $list = fn (string $status) => Experiment::with('campaign:id,name')->where('status', $status)->when($campaign, fn ($q) => $q->where('campaign_id', $campaign));

        return ['running' => $list('running')->orderBy('ends_on')->limit(50)->get(), 'ideas' => $list('idea')->latest('id')->limit(50)->get(), 'done' => $list('done')->latest('finished_at')->latest('id')->limit(50)->get()];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['idea' => 'required|string|max:250', 'how' => 'nullable|string|max:1000', 'watch' => 'nullable|string|max:120', 'campaign_id' => 'nullable|integer']);
        $campaign = isset($data['campaign_id']) ? Campaign::findOrFail($data['campaign_id']) : null;

        return response()->json(['added' => Experiments::add([$data], $campaign)], 201);
    }

    public function suggest(Request $request, AiRouter $ai, Prompts $prompts)
    {
        $id = $request->validate(['campaign_id' => 'nullable|integer'])['campaign_id'] ?? null;
        $campaign = $id ? Campaign::findOrFail($id) : null;
        $figures = $campaign ? array_map(fn ($r) => ['source' => $r->source] + $r->figures, array_slice(Campaigns::results($campaign), 0, 5)) : [];
        $open = Experiment::where('status', '!=', 'done')->latest('id')->limit(20)->pluck('idea')->all();
        $answer = $ai->run($prompts->experiments($campaign, Product::orderByDesc('score')->limit(10)->pluck('title')->all(), $figures, $open));

        return response()->json(['added' => Experiments::add($answer->data['tests'], $campaign)], 201);
    }

    public function start(Request $request, Experiment $experiment)
    {
        $this->experiments->start($experiment, (int) $request->validate(['days' => 'required|in:7,14,28'])['days']);

        return $experiment;
    }

    public function finish(Request $request, Experiment $experiment)
    {
        $data = $request->validate(['result' => ['required', Rule::in(Experiments::RESULTS)], 'learned' => 'nullable|string|max:500']);
        $this->experiments->finish($experiment, $data['result'], $data['learned'] ?? null);

        return $experiment;
    }

    public function destroy(Experiment $experiment)
    {
        $this->experiments->remove($experiment);

        return response()->noContent();
    }
}
