<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Specialists;
use App\Ai\WebSearch;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\ResearchProject;
use App\Models\Task;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ResearchController extends Controller
{
    /** Keeps the monthly use of AI credits small. */
    private const REPEATING = 5;

    public function index(TenantContext $context)
    {
        $profile = $context->tenant()->profile ?? [];
        [$what, $where] = [$profile['category'] ?? null, $profile['countries'][0] ?? 'India'];

        return [
            'projects' => ResearchProject::latest('id')->limit(100)->get(['id', 'title', 'category', 'country', 'status', 'researched_at', 'repeat_at']),
            'can_search' => WebSearch::ready(), 'category' => $what, 'country' => $where,
            'ideas' => $what ? ["What do buyers in {$where} look for in {$what}?", "What do other shops that sell {$what} leave out?", "When do people buy {$what} as a gift?"] : [],
        ];
    }

    public function show(ResearchProject $project)
    {
        return $project;
    }

    public function store(Request $request, Specialists $specialists, TenantContext $context)
    {
        $data = $request->validate(['question' => 'required|string|min:5|max:500', 'category' => 'nullable|string|max:120', 'country' => 'nullable|string|max:80', 'urls' => 'nullable|array|max:5', 'urls.*' => 'url:http,https|max:500']);
        $profile = $context->tenant()->profile ?? [];
        $project = ResearchProject::create(['title' => Str::limit($data['question'], 200), 'question' => $data['question'], 'category' => ($data['category'] ?? null) ?: ($profile['category'] ?? 'Products'), 'country' => ($data['country'] ?? null) ?: ($profile['countries'][0] ?? 'India'), 'source_urls' => $data['urls'] ?? null, 'status' => 'running']);
        $specialists->investigate($project, [trim("{$project->category} {$project->country} {$project->question}")]);

        return response()->json($project->only(['id']), 201);
    }

    public function again(ResearchProject $project, Specialists $specialists)
    {
        $specialists->again($project);

        return $project->refresh();
    }

    /** Once a month, in the background. Each run uses one AI credit. */
    public function repeat(Request $request, ResearchProject $project)
    {
        $on = $request->validate(['on' => 'required|boolean'])['on'];
        if ($on && ! $project->repeat_at && ResearchProject::whereNotNull('repeat_at')->count() >= self::REPEATING) {
            throw new UserError('Up to '.self::REPEATING.' questions can repeat. Turn one off first.');
        }
        $project->update(['repeat_at' => $on ? ($project->repeat_at ?? now()->addMonthNoOverflow()) : null]);

        return $project;
    }

    public function task(Request $request, ResearchProject $project)
    {
        $data = $request->validate(['idea' => 'required|string|max:500']);

        return response()->json(Task::create(['title' => Str::limit($data['idea'], 240), 'type' => 'research', 'link' => "/research/{$project->id}"]), 201);
    }

    /** Turns a finding into a campaign plan. It only uses what the research says, so it costs no AI credit. */
    public function campaign(Request $request, ResearchProject $project)
    {
        $idea = $request->validate(['idea' => 'required|string|max:500'])['idea'];
        $f = $project->findings ?? [];
        $found = collect($f['ideas'] ?? [])->firstWhere('idea', $idea) ?? throw new UserError('This idea is no longer part of the research.');
        $words = collect($f['keywords'] ?? [])->pluck('words')->flatten()->unique()->take(6)->implode(', ');
        $season = $f['seasons'][0]['idea'] ?? null;
        $gaps = collect($f['competitors'] ?? [])->pluck('leaves_out')->filter()->first();
        $name = Str::limit($idea, 80, '');

        $campaign = Campaign::create([
            'name' => $name, 'channel' => 'Facebook', 'objective' => Str::limit(trim("{$idea}. {$found['why']}"), 900), 'status' => 'planning',
            'utm' => ['source' => 'facebook', 'medium' => 'social', 'campaign' => Str::limit(Str::slug($name), 60, '')],
            'plan' => array_values(array_filter([
                'Choose the page people should land on and check its text', $words ? "Use words buyers use: {$words}" : null, $gaps ? "Say what others leave out: {$gaps}" : null, $season ? "Fit it to the season: {$season}" : null,
                'Write two posts and one e-mail for it', 'Compare the results after two weeks',
            ])),
        ]);
        Audit::log('campaign.from_research', $campaign->name);

        return response()->json($campaign->only(['id']), 201);
    }

    public function destroy(ResearchProject $project)
    {
        $project->delete();

        return response()->noContent();
    }
}
