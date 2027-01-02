<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Problem;
use App\Notifications\TaskAssigned;
use App\Reports\Health;
use App\Reports\Problems;
use App\Reports\Why;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What is different than usual, why sales changed, and how the shop is. */
class ProblemController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function health(Health $health)
    {
        return $health->show($this->context->tenant());
    }

    public function why(Request $request)
    {
        return ['why' => Why::show($this->context->tenant(), (int) ($request->validate(['days' => 'nullable|in:7,30'])['days'] ?? 30))];
    }

    public function index(Request $request)
    {
        return Problems::show($this->context->tenant(), $request->validate(['show' => 'nullable|in:open,given,done,ignored'])['show'] ?? 'open');
    }

    public function give(Request $request, Problem $problem)
    {
        $tenant = $this->context->tenant();
        $data = $request->validate(['user_id' => ['nullable', 'integer', Rule::exists('tenant_user', 'user_id')->where('tenant_id', $tenant->id)], 'due_on' => 'nullable|date|after_or_equal:yesterday']);
        $task = Problems::give($problem, $data['user_id'] ?? null, $data['due_on'] ?? null);
        if ($task->user_id && $task->user_id !== $request->user()->id) {
            rescue(fn () => $task->user->notify((new TaskAssigned($tenant->name, $request->user()->name, $task->title, $task->due_on?->format('j M Y')))->brandedFor($tenant)));
        }

        return response()->noContent();
    }

    public function solve(Problem $problem)
    {
        Problems::solve($problem);

        return response()->noContent();
    }

    public function ignore(Request $request, Problem $problem)
    {
        Problems::ignore($problem, $request->validate(['note' => 'nullable|string|max:300'])['note'] ?? null);

        return response()->noContent();
    }

    public function level(Request $request)
    {
        $level = $request->validate(['level' => ['required', Rule::in(Problems::LEVELS)]])['level'];
        $this->context->tenant()->update(['problem_level' => $level]);
        Audit::log('problems.level', $level);

        return response()->noContent();
    }
}
