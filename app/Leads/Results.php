<?php

namespace App\Leads;

use App\Models\AiUsage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\LeadSource;
use App\Models\Task;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** What came out of writing to companies. Counted from the recorded history, nothing is estimated. */
class Results
{
    public function __construct(private TenantContext $context) {}

    public function figures(int $days): array
    {
        $since = CarbonImmutable::now()->subDays($days);
        $companies = $this->contacted($since);
        $waits = $companies->pluck('wait')->filter(fn ($w) => $w !== null);
        $answered = $companies->where('answered', true)->count();
        $new = Lead::where('created_at', '>=', $since)->selectRaw('COUNT(*) as n, COALESCE(SUM(CASE WHEN fit_score >= 80 THEN 1 ELSE 0 END), 0) as good')->toBase()->first();
        $followUps = fn () => Task::where('type', 'follow_up');

        return [
            'new' => ['added' => (int) $new->n, 'good' => (int) $new->good],
            'contacted' => $companies->count(), 'answered' => $answered, 'won' => $companies->where('won', true)->count(), 'lost' => $companies->where('status', 'lost')->count(),
            'days_to_answer' => $waits->isEmpty() ? null : round($waits->median(), 1),
            'follow_ups' => ['done' => $followUps()->where('status', 'done')->where('updated_at', '>=', $since)->count(), 'late' => $followUps()->where('status', 'open')->whereDate('due_on', '<', now($this->context->tenant()->timezone)->toDateString())->count()],
            'credits' => (int) AiUsage::where('task', 'outreach')->where('status', 'succeeded')->where('created_at', '>=', $since)->sum('credits'),
            'by' => ['business_type' => $this->group($companies, 'business_type'), 'country' => $this->group($companies, 'country'), 'source' => $this->group($companies, 'source')],
        ];
    }

    /** Every company that got its first message in this time, and what happened to it until today. */
    private function contacted(CarbonImmutable $since)
    {
        $first = "MIN(CASE WHEN type = 'message' OR (type = 'status' AND text = 'contacted') THEN created_at END)";
        $answer = "MIN(CASE WHEN type = 'status' AND text IN ('replied', 'opportunity', 'won') THEN created_at END)";
        $events = LeadEvent::groupBy('lead_id')->havingRaw("{$first} >= ?", [$since])->selectRaw("lead_id, {$first} as contacted_at, {$answer} as answered_at")->toBase()->get()->keyBy('lead_id');

        return $events->keys()->chunk(500)->flatMap(function ($ids) use ($events) {
            $sources = LeadSource::whereIn('lead_id', $ids)->orderByDesc('id')->toBase()->pluck('type', 'lead_id'); // The oldest one stays.

            return Lead::whereIn('id', $ids)->toBase()->get(['id', 'status', 'country', 'business_type'])->map(function ($l) use ($events, $sources) {
                $e = $events[$l->id];
                // An answer that somebody took back, because it was a slip, does not count.
                $answered = $e->answered_at !== null && ! in_array($l->status, ['new', 'qualified', 'contacted'], true);

                return ['status' => $l->status, 'country' => $l->country, 'business_type' => $l->business_type, 'source' => $sources[$l->id] ?? null, 'answered' => $answered, 'won' => $l->status === 'won',
                    'wait' => $answered && $e->answered_at >= $e->contacted_at ? CarbonImmutable::parse($e->contacted_at)->diffInDays($e->answered_at) : null];
            });
        });
    }

    /** @return list<array{name: ?string, contacted: int, answered: int, won: int}> */
    private function group($companies, string $key): array
    {
        return $companies->groupBy(fn ($c) => mb_strtolower((string) $c[$key]))->map(fn ($g) => ['name' => $g[0][$key], 'contacted' => $g->count(), 'answered' => $g->where('answered', true)->count(), 'won' => $g->where('won', true)->count()])
            ->sortBy([['contacted', 'desc'], ['answered', 'desc']])->take(10)->values()->all();
    }
}
