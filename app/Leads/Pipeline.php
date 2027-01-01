<?php

namespace App\Leads;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\Task;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** All companies by stage, with what the open and won ones are worth. */
class Pipeline
{
    public const STAGES = ['new', 'qualified', 'contacted', 'replied', 'opportunity', 'won'];

    private const SHOWN = 6;

    public function __construct(private TenantContext $context, private Results $results) {}

    public function board(?int $owner): array
    {
        $mine = fn () => Lead::when($owner, fn ($q) => $q->where('owner_id', $owner));
        $sums = $mine()->whereIn('status', self::STAGES)->groupBy('status', 'currency')->selectRaw('status, currency, COUNT(*) as n, SUM(value) as worth')->toBase()->get()->groupBy('status');
        $money = fn ($rows) => $rows->filter(fn ($r) => $r->worth > 0)->map(fn ($r) => ['currency' => $r->currency, 'value' => (float) $r->worth])->sortByDesc('value')->values()->all();
        $stages = array_map(fn ($s) => [
            'key' => $s, 'count' => (int) ($sums[$s] ?? collect())->sum('n'), 'worth' => $money($sums[$s] ?? collect()),
            'leads' => $mine()->where('status', $s)->with('owner:id,name')->orderByRaw('CASE WHEN value IS NULL THEN 1 ELSE 0 END')->orderByDesc('value')->orderByDesc('fit_score')->orderByDesc('id')->limit(self::SHOWN)->get(['id', 'company', 'country', 'business_type', 'fit_score', 'status', 'value', 'currency', 'owner_id']),
        ], self::STAGES);
        $quarter = CarbonImmutable::now($this->context->tenant()->timezone)->firstOfQuarter()->utc();
        $won = $mine()->where('status', 'won')->where('stage_at', '>=', $quarter)->groupBy('currency')->selectRaw('currency, COUNT(*) as n, SUM(value) as worth')->toBase()->get();
        $r = $this->results->figures(90);

        return ['stages' => $stages, 'open' => $stages[4]['worth'], 'replies' => ['answered' => $r['answered'], 'contacted' => $r['contacted']], 'won' => ['count' => (int) $won->sum('n'), 'worth' => $money($won)], 'next' => $this->next($mine)];
    }

    /** Who waits for an answer, and who should be reminded. */
    private function next(callable $mine): array
    {
        $today = CarbonImmutable::now($this->context->tenant()->timezone)->toDateString();
        $last = LeadEvent::where('type', 'message')->whereColumn('lead_events.lead_id', 'leads.id')->whereColumn('lead_events.created_at', '>=', 'leads.stage_at');
        $answers = $mine()->where('status', 'replied')->whereNotExists($last->toBase())->orderBy('stage_at')->limit(5)->get(['id', 'company', 'stage_at'])->map(fn ($l) => ['id' => $l->id, 'company' => $l->company, 'kind' => 'answer', 'at' => $l->stage_at]);
        $due = Task::where('type', 'follow_up')->where('status', 'open')->whereDate('due_on', '<=', $today)->whereIn('lead_id', $mine()->whereNotIn('status', ['suppressed', 'lost'])->select('id'))->orderBy('due_on')->limit(5)->get(['lead_id', 'due_on']);
        $names = Lead::whereIn('id', $due->pluck('lead_id'))->pluck('company', 'id');

        return [...$answers, ...$due->map(fn ($t) => ['id' => $t->lead_id, 'company' => $names[$t->lead_id], 'kind' => 'remind', 'at' => $t->due_on->toDateString()])];
    }
}
