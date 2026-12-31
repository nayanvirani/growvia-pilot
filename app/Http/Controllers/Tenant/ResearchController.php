<?php

namespace App\Http\Controllers\Tenant;

use App\Agent\Specialists;
use App\Ai\WebSearch;
use App\Http\Controllers\Controller;
use App\Models\ResearchProject;
use App\Models\Task;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ResearchController extends Controller
{
    public function index(TenantContext $context)
    {
        $profile = $context->tenant()->profile ?? [];
        [$what, $where] = [$profile['category'] ?? null, $profile['countries'][0] ?? 'India'];

        return [
            'projects' => ResearchProject::latest('id')->limit(100)->get(['id', 'title', 'category', 'country', 'status', 'researched_at']),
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
        $specialists->investigate($project, [trim("{$project->category} {$project->country} {$project->question}")]);

        return $project->refresh();
    }

    public function task(Request $request, ResearchProject $project)
    {
        $data = $request->validate(['idea' => 'required|string|max:500']);

        return response()->json(Task::create(['title' => Str::limit($data['idea'], 240), 'type' => 'research', 'link' => "/research/{$project->id}"]), 201);
    }

    public function destroy(ResearchProject $project)
    {
        $project->delete();

        return response()->noContent();
    }
}
