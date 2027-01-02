<?php

namespace App\Growth;

use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Support\Words;

/** Finds “pause the festive ad” in a question. It only prepares the change. A person always presses yes. */
class Commands
{
    private const DO = '/(?:^|[,.;!?]|\band\b|\bthen\b)\s*(?:please\s+|and\s+|then\s+)*(pause|stop|switch off|turn off|switch on|turn on|start|resume)\s+(?:the\s+|my\s+)?(.{2,80}?)(?:\s+(?:ads?|campaign))(?=$|[\s,.;!?])/iu';

    public function __construct(private AdChanges $changes) {}

    /** @return array{rest: string, approval: ?Approval, say: ?string} What is left to answer, and what was prepared */
    public function find(string $text, int $userId): array
    {
        if (! preg_match(self::DO, $text, $m, PREG_OFFSET_CAPTURE)) {
            return ['rest' => $text, 'approval' => null, 'say' => null];
        }
        $rest = trim(preg_replace('/\s+/u', ' ', substr($text, 0, $m[0][1]).' '.substr($text, $m[0][1] + strlen($m[0][0]))), ' ,.;');
        $what = in_array(mb_strtolower($m[1][0]), ['pause', 'stop', 'switch off', 'turn off'], true) ? 'off' : 'on';
        $wanted = Words::of($m[2][0]);
        $can = $this->changes->sources();
        $fits = $can && $wanted ? CampaignMetric::whereIn('source', $can)->limit(500)->get()->filter(fn ($c) => isset($c->figures['ref']) && Words::share($wanted, Words::of($c->campaign_name)) === 1.0)->unique(fn ($c) => "{$c->source}{$c->figures['ref']}")->values() : collect();
        if ($fits->count() !== 1) {
            return ['rest' => $rest, 'approval' => null, 'say' => match (true) {
                ! $can => 'Ads cannot be changed from here yet. Connect Meta or Google and allow changes.',
                $fits->isEmpty() => "I found no ad called “{$m[2][0]}”. Look under Campaigns, Ads.",
                default => 'Several ads fit “'.$m[2][0].'”: '.$fits->take(4)->pluck('campaign_name')->implode(', ').'. Say the whole name.',
            }];
        }
        $approval = $this->changes->request($fits[0]->source, (string) $fits[0]->figures['ref'], $what, null, $userId);

        return ['rest' => $rest, 'approval' => $approval, 'say' => 'I prepared it: '.$approval->title.'. Nothing happens before your yes.'];
    }
}
