<?php

namespace App\Campaigns;

use App\Models\Campaign;
use App\Models\Experiment;
use App\Models\Task;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Small tests: try one change, look at one figure, note what happened. The AI reads the notes before it plans. */
class Experiments
{
    public const RESULTS = ['better', 'same', 'worse'];

    public function __construct(private TenantContext $context) {}

    /** What was tested most recently, for the AI. */
    public static function tried(): array
    {
        return Experiment::where('status', 'done')->latest('finished_at')->latest('id')->limit(12)->get(['idea', 'result', 'learned'])->map(fn ($e) => array_filter($e->only(['idea', 'result', 'learned'])))->all();
    }

    /** Keeps new ideas and leaves out those that are already there. @return int How many were added */
    public static function add(array $ideas, ?Campaign $campaign = null): int
    {
        $text = fn ($v, int $max) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $known = Experiment::latest('id')->limit(500)->pluck('idea')->map(fn ($i) => mb_strtolower($i))->flip();
        $added = 0;
        foreach (array_slice($ideas, 0, 3) as $i) {
            $idea = $text($i['idea'] ?? null, 250);
            if ($idea === null || isset($known[mb_strtolower($idea)])) {
                continue;
            }
            Experiment::create(['campaign_id' => $campaign?->id, 'idea' => $idea, 'how' => $text($i['how'] ?? null, 1000), 'watch' => $text($i['watch'] ?? null, 120)]);
            $known[mb_strtolower($idea)] = true;
            $added++;
        }

        return $added;
    }

    /** A task reminds the team on the last day. */
    public function start(Experiment $e, int $days): void
    {
        if ($e->status !== 'idea') {
            throw new UserError('This test was already started.');
        }
        $end = now($this->context->tenant()->timezone)->addDays($days)->toDateString();
        DB::transaction(function () use ($e, $end) {
            $task = Task::create(['type' => 'test', 'title' => mb_substr("See how the test went: {$e->idea}", 0, 250), 'details' => $e->watch ? "Look at: {$e->watch}" : null, 'link' => '/campaigns/tests', 'due_on' => $end]);
            $e->update(['status' => 'running', 'ends_on' => $end, 'task_id' => $task->id]);
        });
    }

    /** Also corrects the result of a finished test. */
    public function finish(Experiment $e, string $result, ?string $learned): void
    {
        if ($e->status === 'idea') {
            throw new UserError('Start the test first.');
        }
        DB::transaction(function () use ($e, $result, $learned) {
            $e->task?->update(['status' => 'done']);
            $e->update(['status' => 'done', 'result' => $result, 'learned' => $learned, 'finished_at' => $e->finished_at ?? now()]);
        });
    }

    public function remove(Experiment $e): void
    {
        DB::transaction(function () use ($e) {
            if ($e->status === 'running') {
                $e->task?->delete();
            }
            $e->delete();
        });
    }
}
