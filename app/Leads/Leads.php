<?php

namespace App\Leads;

use App\Billing\PlanLimits;
use App\Models\Icp;
use App\Models\Lead;
use App\Models\Suppression;
use App\Support\SafeHttp;
use App\Support\UserError;

class Leads
{
    public function __construct(private PlanLimits $limits) {}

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
        $lead->sources()->updateOrCreate(['type' => 'website', 'source_url' => $page['url']], ['collected_at' => now(), 'evidence' => ['title' => $page['title'], 'description' => $page['description'], 'matched' => $matched, 'excerpt' => mb_substr($page['text'], 0, 600)]]);
        if (! $lead->description && $page['description']) {
            $lead->update(['description' => $page['description']]);
        }

        return $this->score($lead);
    }

    public function score(Lead $lead): Lead
    {
        $lead->load('icp', 'sources');
        [$score, $reasons] = self::evaluate($lead, $lead->icp);
        $lead->update(['fit_score' => $score, 'score_reasons' => $reasons]);

        return $lead;
    }

    /** @return array{0: int, 1: list<array{label: string, points: int, max: int}>} */
    public static function evaluate(Lead $lead, ?Icp $icp): array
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
        $reasons = [
            ['label' => $hits ? 'Mentions '.implode(', ', array_slice($hits, 0, 4)) : 'None of your words found on its pages', 'points' => (int) min(40, round(40 * count($hits) / max(1, min(3, count($keywords))))), 'max' => 40],
            ['label' => $country ? "{$lead->country} is a target country" : ($lead->country ? "{$lead->country} is not a target country" : 'Country is not known'), 'points' => $country ? 25 : 0, 'max' => 25],
            ['label' => $type ? "Is a match: {$lead->business_type}" : ($lead->business_type ? "{$lead->business_type} is not in your profile" : 'Kind of business is not known'), 'points' => $type ? 25 : 0, 'max' => 25],
            ['label' => $seen ? 'Its own website was read' : 'Its website was not read yet', 'points' => $seen ? 10 : 0, 'max' => 10],
        ];

        return [array_sum(array_column($reasons, 'points')), $reasons];
    }

    public function suppress(Lead $lead, ?string $reason): void
    {
        Suppression::firstOrCreate(['dedupe_key' => $lead->dedupe_key], ['reason' => $reason]);
        $lead->update(['status' => 'suppressed']);
    }
}
