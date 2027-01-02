<?php

namespace App\Leads;

use App\Billing\PlanLimits;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Suppression;
use App\Models\Task;
use App\Support\Audit;
use App\Support\SafeHttp;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;

class Leads
{
    /** Days until the first reminder after a message. */
    private const FOLLOW_UP = 7;

    /** What a full match is worth. The first five can be changed and make 90 together, so a score always ends at 100. */
    public const WEIGHTS = ['products' => 35, 'country' => 15, 'kind' => 15, 'proof' => 15, 'recent' => 10];

    private const CONTACT = 10;

    /** A company that seems to buy or grow right now. */
    private const SIGNAL = 10;

    public function __construct(private PlanLimits $limits, private WorkflowEngine $workflows, private TenantContext $context) {}

    /** Every change of status goes through here, so that the history, tasks and automations stay in step. */
    public function move(Lead $lead, string $status): void
    {
        if ($lead->status === $status) {
            return;
        }
        $lead->update(['status' => $status, 'stage_at' => now()]);
        $this->note($lead, 'status', $status);
        $open = fn (array $types) => $lead->tasks()->where('status', 'open')->whereIn('type', $types);
        if ($status === 'contacted') {
            $open(['outreach'])->update(['status' => 'done']);
            if ($open(['follow_up'])->doesntExist()) {
                $this->followUp($lead, now($this->context->tenant()->timezone)->addDays(self::FOLLOW_UP)->toDateString());
            }
        } elseif (in_array($status, ['replied', 'opportunity', 'won', 'lost', 'suppressed'], true)) {
            $open($status === 'suppressed' ? ['outreach', 'follow_up'] : ['follow_up'])->delete(); // Nobody should be chased after an answer.
        }
        Audit::log($status === 'suppressed' ? 'lead.suppressed' : 'lead.status_changed', $lead->company, ['status' => $status]);
        if ($status !== 'suppressed') {
            $about = ['lead_id' => $lead->id, 'company' => $lead->company, 'country' => $lead->country, 'status' => $status, 'score' => $lead->fit_score];
            $key = "lead:{$lead->id}:{$status}:".$lead->updated_at->getTimestamp();
            $this->workflows->fireAll([['lead.status_changed', $about, $key], ...($status === 'replied' ? [['lead.replied', $about, $key]] : [])]);
        }
    }

    public function note(Lead $lead, string $type, ?string $text = null): void
    {
        $lead->events()->create(['type' => $type, 'text' => $text, 'user_id' => Audit::userId()]);
    }

    /** One open reminder for each company. It is a normal task, so it shows up where people already look. */
    public function followUp(Lead $lead, ?string $day): void
    {
        $open = ['type' => 'follow_up', 'status' => 'open'];
        $day ? $lead->tasks()->updateOrCreate($open, ['title' => mb_substr("Follow up with {$lead->company}", 0, 250), 'link' => "/leads/{$lead->id}", 'due_on' => $day]) : $lead->tasks()->where($open)->delete();
    }

    /** A person ticked a task about a company. Sending the first message also moves the company on. */
    public function taskDone(Task $task): void
    {
        $lead = $task->lead_id ? Lead::find($task->lead_id) : null;
        if (! $lead || ! in_array($task->type, ['outreach', 'follow_up'], true)) {
            return;
        }
        $this->note($lead, $task->type === 'outreach' ? 'message' : 'follow_up');
        if ($task->type === 'outreach' && in_array($lead->status, ['new', 'qualified'], true)) {
            $this->move($lead, 'contacted');
        }
    }

    /** Company website host when there is one, otherwise name plus country. */
    public static function key(string $company, ?string $website, ?string $country): string
    {
        $host = $website ? parse_url(str_contains($website, '://') ? $website : "https://{$website}", PHP_URL_HOST) : null;
        if ($host) {
            return preg_replace('/^www\./', '', strtolower($host));
        }

        return mb_substr('name:'.trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($company)), '-').':'.mb_strtolower((string) $country), 0, 250);
    }

    /** Every lead needs a source address: nothing enters without one. */
    public function add(array $data, string $sourceUrl, string $sourceType, ?Icp $icp = null, array $evidence = []): Lead
    {
        $key = self::key($data['company'], $data['website'] ?? null, $data['country'] ?? null);
        if (Suppression::where('dedupe_key', $key)->exists()) {
            throw new UserError('This company is on your do-not-contact list.');
        }
        $lead = Lead::where('dedupe_key', $key)->first()
            ?? $this->limits->within('leads', fn () => Lead::create($data + ['dedupe_key' => $key, 'icp_id' => $icp?->id]));
        if (! $lead->wasRecentlyCreated) {
            // Fill gaps only, never overwrite what a person already recorded.
            $lead->update(array_filter($data, fn ($v, $k) => $v && ! $lead->{$k}, ARRAY_FILTER_USE_BOTH));
        }
        $lead->sources()->firstOrCreate(['source_url' => $sourceUrl], ['type' => $sourceType, 'collected_at' => now(), 'evidence' => $evidence ?: null]);

        return $this->score($lead);
    }

    /** Reads the company's own public homepage and keeps what it says as evidence. */
    public function enrich(Lead $lead): Lead
    {
        if (! $lead->website) {
            throw new UserError('Add a website first.');
        }
        $page = SafeHttp::page(str_contains($lead->website, '://') ? $lead->website : 'https://'.$lead->website);
        $text = mb_strtolower($page['title'].' '.$page['description'].' '.$page['text']);
        $matched = array_values(array_filter($lead->icp?->keywords ?? [], fn ($k) => $k !== '' && str_contains($text, mb_strtolower($k))));
        $signals = self::found($lead->icp?->signals, $text);
        $lead->sources()->updateOrCreate(['type' => 'website', 'source_url' => $page['url']], ['collected_at' => now(), 'evidence' => ['title' => $page['title'], 'description' => $page['description'], 'matched' => $matched, 'signals' => $signals, 'contact' => self::contact($page), 'excerpt' => mb_substr($page['text'], 0, 600)]]);
        if (! $lead->description && $page['description']) {
            $lead->update(['description' => $page['description']]);
        }

        return $this->score($lead);
    }

    /** @return list<string> The words of a list that stand in a text in small letters */
    private static function found(?array $words, string $text): array
    {
        return array_values(array_filter($words ?? [], fn ($w) => trim($w) !== '' && str_contains($text, mb_strtolower(trim($w)))));
    }

    /** How far the details of a company can be trusted, which is something else than how well it fits. @return array{level: string, why: string} */
    public static function sure(Lead $lead): array
    {
        $own = $lead->sources->firstWhere('type', 'website');
        $missing = array_keys(array_filter(['its country' => ! $lead->country, 'its kind of business' => ! $lead->business_type, 'a way to contact it' => ! $lead->contact_channel && empty($own?->evidence['contact'])]));

        return match (true) {
            ! $own && $lead->sources->every(fn ($s) => in_array($s->type, ['manual', 'import'], true)) => ['level' => 'low', 'why' => 'Nobody has checked these details against its own website yet.'],
            ! $own => ['level' => 'medium', 'why' => 'The details come from one public source. Its own website was not read yet.'],
            $own->collected_at->lt(now()->subDays(180)) => ['level' => 'medium', 'why' => 'Its website was read more than half a year ago.'],
            $missing !== [] => ['level' => 'medium', 'why' => 'Its website was read, but '.implode(' and ', $missing).(count($missing) > 1 ? ' are' : ' is').' not known.'],
            default => ['level' => 'high', 'why' => 'Its own website was read on '.$own->collected_at->format('j M Y').' and the most important details are there.'],
        };
    }

    public function score(Lead $lead): Lead
    {
        $lead->load('icp', 'sources');
        [$score, $reasons] = self::evaluate($lead, $lead->icp, $lead->icp ? $this->lessons($lead->icp) : [], $this->weights());
        $lead->update(['fit_score' => $score, 'score_reasons' => $reasons]);

        return $lead;
    }

    public function weights(): array
    {
        return [...self::WEIGHTS, ...($this->context->tenant()->lead_weights ?? [])];
    }

    /** New weights, or the passing of time, change every score. */
    public function rescoreAll(): void
    {
        $this->context->tenant()->update(['leads_scored_on' => now()->toDateString()]);
        Icp::all()->each(fn ($icp) => $this->rescore($icp, all: true));
    }

    /** Whether the page shows how to reach the company. What it shows is not copied. */
    private static function contact(array $page): bool
    {
        return (bool) preg_match('/href=["\'](mailto|tel):|<form[^>]*>(?:(?!<\/form>).)*<textarea/is', $page['html']) || array_any($page['links'], fn ($l) => preg_match('#/(contact|kontakt|contacto|contatti|contactez|contact-us|impressum|imprint)#i', $l));
    }

    /** How companies of each kind answered so far: [kind => [replied or bought, said no]]. */
    public function lessons(Icp $icp): array
    {
        $seen = [];
        foreach (Lead::where('icp_id', $icp->id)->whereIn('status', ['replied', 'opportunity', 'won', 'lost'])->whereNotNull('business_type')->groupBy('business_type', 'status')->selectRaw('business_type, status, COUNT(*) as n')->toBase()->get() as $row) {
            $kind = mb_strtolower($row->business_type);
            $seen[$kind] ??= [0, 0];
            $seen[$kind][$row->status === 'lost' ? 1 : 0] += (int) $row->n;
        }

        return $seen;
    }

    /** Scores the companies of an ideal customer again: those nobody has written to yet, or all of them. */
    public function rescore(Icp $icp, bool $all = false): void
    {
        $lessons = $this->lessons($icp);
        $weights = $this->weights();
        Lead::where('icp_id', $icp->id)->when(! $all, fn ($q) => $q->whereIn('status', ['new', 'qualified']))->with('sources')->chunkById(200, fn ($leads) => $leads->each(function ($lead) use ($icp, $lessons, $weights) {
            [$score, $reasons] = self::evaluate($lead, $icp, $lessons, $weights);
            $lead->update(['fit_score' => $score, 'score_reasons' => $reasons]);
        }));
    }

    /**
     * @param  array<string, array{0: int, 1: int}>  $lessons
     * @return array{0: int, 1: list<array{label: string, points: int, max: int}>}
     */
    public static function evaluate(Lead $lead, ?Icp $icp, array $lessons = [], array $weights = self::WEIGHTS): array
    {
        if (! $icp) {
            return [0, [['label' => 'Choose an ideal customer to score this company', 'points' => 0, 'max' => 100]]];
        }
        $seen = $lead->sources->firstWhere('type', 'website')?->evidence ?? [];
        $text = mb_strtolower(implode(' ', array_filter([$lead->company, $lead->business_type, $lead->description, $seen['title'] ?? '', $seen['description'] ?? '', $seen['excerpt'] ?? '', implode(' ', $seen['matched'] ?? [])])));
        foreach ($icp->exclusions ?? [] as $word) {
            if ($word !== '' && str_contains($text, mb_strtolower($word))) {
                return [0, [['label' => "Matches \"{$word}\", which you want to leave out", 'points' => 0, 'max' => 100]]];
            }
        }
        $in = fn (?string $value, ?array $list) => $value && in_array(mb_strtolower($value), array_map('mb_strtolower', $list ?? []), true);
        $keywords = $icp->keywords ?: [$icp->product_category];
        $hits = array_values(array_filter($keywords, fn ($k) => $k !== '' && str_contains($text, mb_strtolower($k))));
        $country = $in($lead->country, $icp->countries);
        $type = $in($lead->business_type, $icp->business_types);
        $newest = $lead->sources->max('collected_at');
        $fresh = match (true) {
            $newest === null => 0, $newest->gte(now()->subDays(90)) => 1, $newest->gte(now()->subDays(180)) => 0.5, default => 0,
        };
        $reach = $lead->contact_channel || ! empty($seen['contact']);
        $part = fn (string $key, float $share) => ['points' => (int) round($weights[$key] * $share), 'max' => $weights[$key]];
        $reasons = [
            ['label' => $hits ? 'Mentions '.implode(', ', array_slice($hits, 0, 4)) : 'None of your words found on its pages'] + $part('products', min(1, count($hits) / max(1, min(3, count($keywords))))),
            ['label' => $country ? "{$lead->country} is a target country" : ($lead->country ? "{$lead->country} is not a target country" : 'Country is not known')] + $part('country', (float) $country),
            ['label' => $type ? "Is a match: {$lead->business_type}" : ($lead->business_type ? "{$lead->business_type} is not in your profile" : 'Kind of business is not known')] + $part('kind', (float) $type),
            ['label' => $seen ? 'Its own website was read' : 'Its website was not read yet'] + $part('proof', $seen ? 1 : ($lead->sources->isEmpty() ? 0 : 1 / 3)),
            ['label' => $newest ? 'Last checked on '.$newest->format('j M Y') : 'Never checked'] + $part('recent', $fresh),
            ['label' => $reach ? 'Can be contacted' : 'No way to contact it is known yet', 'points' => $reach ? self::CONTACT : 0, 'max' => self::CONTACT],
        ];

        if ($signs = self::found($icp->signals, $text.' '.mb_strtolower(implode(' ', $seen['signals'] ?? [])))) {
            $reasons[] = ['label' => 'Buying sign: '.implode(', ', array_slice($signs, 0, 3)), 'points' => self::SIGNAL, 'max' => 0];
        }

        [$good, $bad] = $lessons[mb_strtolower((string) $lead->business_type)] ?? [0, 0];
        // Three answers are the least that says anything. The effect stays small, so one bad week cannot hide a good company.
        if ($good + $bad >= 3 && $points = (int) round(15 * ($good - $bad) / ($good + $bad))) {
            $reasons[] = ['label' => "{$good} of ".($good + $bad).' similar companies replied or bought', 'points' => $points, 'max' => 0];
        }

        return [max(0, min(100, array_sum(array_column($reasons, 'points')))), $reasons];
    }

    public function suppress(Lead $lead, ?string $reason): void
    {
        Suppression::firstOrCreate(['dedupe_key' => $lead->dedupe_key], ['reason' => $reason]);
        $this->move($lead, 'suppressed');
    }
}
