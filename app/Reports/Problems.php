<?php

namespace App\Reports;

use App\Models\Problem;
use App\Models\Task;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\UserError;

/** Keeps what Unusual finds until somebody solved it. Each problem is there once, however often it comes back. */
class Problems
{
    /** Days a problem stays silent after somebody said that it is none. */
    private const SILENT = 60;

    /** Days until we look whether a solved problem is really gone. */
    private const CHECK = 7;

    public const LEVELS = ['less', 'normal', 'more'];

    /** What must not be told right now: “not a problem”, or solved and not checked yet. @return list<string> */
    public static function quiet(): array
    {
        return Problem::where(fn ($q) => $q->where('status', 'ignored')->where('closed_at', '>', now()->subDays(self::SILENT)))
            ->orWhere(fn ($q) => $q->where('status', 'solved')->where('check_on', '>', now()->toDateString()))->pluck('key')->all();
    }

    /** @param list<array{key: string, good: bool, size: string, text: string, link: string}> $items What was found today */
    public static function keep(array $items): void
    {
        $items = array_column(array_filter($items, fn ($i) => ! $i['good']), null, 'key');
        $known = Problem::whereIn('key', array_keys($items))->get()->keyBy('key');
        foreach ($items as $key => $i) {
            $seen = ['size' => $i['size'], 'text' => mb_substr($i['text'], 0, 600), 'link' => $i['link'], 'seen_at' => now()];
            $p = $known[$key] ?? null;
            if (! $p) {
                Problem::create(['key' => $key, 'status' => 'open'] + $seen);
            } elseif (in_array($p->status, ['open', 'given'], true)) {
                $p->update($seen);
            } else {
                $p->update($seen + ['status' => 'open', 'times' => $p->times + 1, 'task_id' => null, 'closed_at' => null, 'check_on' => null,
                    'note' => $p->status === 'solved' ? 'It was marked as solved, but it is still there.' : null]);
            }
        }
        $fresh = Unusual::current();
        foreach (Problem::whereIn('status', ['open', 'given', 'solved'])->whereNotIn('key', array_keys($items))->get() as $p) {
            if (! $fresh && ! Unusual::separate($p->key)) {
                continue; // Without fresh orders nobody can say that it is over.
            }
            if ($p->status === 'open') {
                $p->update(['status' => 'gone', 'closed_at' => now()]);
            } elseif ($p->status === 'solved' && $p->check_on?->lte(now())) {
                $p->update(['check_on' => null, 'note' => 'Checked: it did not come back.']);
            }
        }
        Problem::whereIn('status', ['gone', 'solved', 'ignored'])->where('closed_at', '<', now()->subDays(365))->delete();
    }

    public static function show(Tenant $tenant, string $show): array
    {
        $count = Problem::groupBy('status')->selectRaw('status, COUNT(*) as n')->toBase()->pluck('n', 'status');
        $month = now()->subDays(30);
        $states = ['open' => ['open'], 'given' => ['given'], 'done' => ['solved', 'gone'], 'ignored' => ['ignored']][$show];

        return [
            'counts' => ['open' => (int) ($count['open'] ?? 0), 'given' => (int) ($count['given'] ?? 0), 'high' => Problem::where('status', 'open')->where('size', 'high')->count(),
                'done' => Problem::whereIn('status', ['solved', 'gone'])->where('closed_at', '>=', $month)->count(), 'ignored' => (int) ($count['ignored'] ?? 0)],
            'items' => Problem::with('task:id,tenant_id,user_id,due_on,status', 'task.user:id,name')->whereIn('status', $states)->orderByRaw("CASE WHEN size = 'high' THEN 0 ELSE 1 END")->latest('seen_at')->latest('id')->limit(100)->get(),
            'level' => $tenant->problem_level, 'checked' => $tenant->unusual['day'] ?? null,
        ];
    }

    /** Becomes a task of somebody. When the task is done, the problem counts as solved and is checked later. */
    public static function give(Problem $p, ?int $user, ?string $due): Task
    {
        self::assertOpen($p);
        $task = Task::create(['title' => mb_strimwidth($p->text, 0, 200, '…'), 'details' => $p->text, 'type' => 'problem', 'link' => $p->link, 'user_id' => $user, 'due_on' => $due]);
        if ($p->task_id) {
            Task::whereKey($p->task_id)->where('status', 'open')->delete(); // Given to somebody else.
        }
        $p->update(['status' => 'given', 'task_id' => $task->id]);
        Audit::log('problem.given', $p->text);

        return $task;
    }

    public static function solve(Problem $p): void
    {
        self::assertOpen($p);
        Task::whereKey($p->task_id)->where('status', 'open')->update(['status' => 'done']);
        $p->update(['status' => 'solved', 'closed_at' => now(), 'check_on' => now()->addDays(self::CHECK)->toDateString(), 'note' => null]);
        Audit::log('problem.solved', $p->text);
    }

    public static function ignore(Problem $p, ?string $why): void
    {
        self::assertOpen($p);
        Task::whereKey($p->task_id)->where('status', 'open')->delete();
        $p->update(['status' => 'ignored', 'closed_at' => now(), 'check_on' => null, 'note' => $why, 'task_id' => null]);
        Audit::log('problem.ignored', $p->text);
    }

    public static function taskDone(Task $task): void
    {
        if ($task->type === 'problem' && $p = Problem::where('task_id', $task->id)->where('status', 'given')->first()) {
            self::solve($p);
        }
    }

    private static function assertOpen(Problem $p): void
    {
        if (! in_array($p->status, ['open', 'given'], true)) {
            throw new UserError('This problem is closed already. Load the page again.');
        }
    }
}
