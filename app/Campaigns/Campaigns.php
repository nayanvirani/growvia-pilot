<?php

namespace App\Campaigns;

use App\Channels\Channels;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use App\Workflows\WorkflowEngine;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Dates, targets and copies of campaigns. Nothing here changes ad spend or publishes. */
class Campaigns
{
    /** What can be a target, and the name accounts report it under. */
    public const TARGETS = ['visits' => 'sessions', 'clicks' => 'clicks', 'conversions' => 'conversions', 'revenue' => 'revenue', 'opens' => 'opens'];

    public function __construct(private WorkflowEngine $workflows, private TenantContext $context) {}

    /** Tells automations about a new status. */
    public function moved(Campaign $campaign): void
    {
        $about = ['campaign_id' => $campaign->id, 'title' => $campaign->name, 'status' => $campaign->status];
        $key = "campaign:{$campaign->id}:{$campaign->status}:".$campaign->updated_at->getTimestamp();
        $this->workflows->fireAll([['campaign.status_changed', $about, $key], ...($campaign->status === 'finished' ? [['campaign.ended', $about, $key]] : [])]);
    }

    /** Starts and ends campaigns on the days their owner chose. A paused one stays as it is. */
    public function due(): void
    {
        $today = now($this->context->tenant()->timezone)->toDateString();
        $ended = fn ($q) => $q->whereNotNull('ends_on')->whereDate('ends_on', '<', $today);
        foreach (Campaign::where('status', 'active')->where($ended)->get() as $campaign) {
            $campaign->update(['status' => 'finished']);
            Audit::alert("The campaign \"{$campaign->name}\" has ended. See what it brought.", 'info', "/campaigns/{$campaign->id}");
            $this->moved($campaign);
        }
        foreach (Campaign::where('status', 'planning')->whereDate('starts_on', '<=', $today)->whereNot($ended)->get() as $campaign) {
            $campaign->update(['status' => 'active']);
            Audit::alert("The campaign \"{$campaign->name}\" starts today.", 'info', "/campaigns/{$campaign->id}");
            $this->moved($campaign);
        }
    }

    /** Figures of every account that knows this campaign by its name or by the name in its link. */
    public static function results(Campaign $campaign, ?array $all = null): array
    {
        $names = array_unique(array_map(mb_strtolower(...), array_filter([$campaign->name, $campaign->utm['campaign'] ?? null])));

        return $all === null ? array_merge(...array_map(Channels::results(...), array_values($names)))
            : array_values(array_filter($all, fn ($r) => in_array(mb_strtolower($r->campaign_name), $names, true)));
    }

    /** The highest figure one account reports. Accounts count the same sale, so adding them up would be wrong. */
    public static function progress(Campaign $campaign, array $results): ?array
    {
        if (! $campaign->target_metric) {
            return null;
        }
        $key = self::TARGETS[$campaign->target_metric];
        $best = collect($results)->filter(fn ($r) => isset($r->figures[$key]))->sortByDesc(fn ($r) => (float) $r->figures[$key])->first();

        return ['value' => $best ? (float) $best->figures[$key] : null, 'source' => $best?->source, 'currency' => $key === 'revenue' ? ($best->figures['currency'] ?? null) : null];
    }

    /** A new campaign with the same settings. Its texts are drafts again, so each one is approved again. */
    public function copy(Campaign $from, string $name, bool $texts): Campaign
    {
        return DB::transaction(function () use ($from, $name, $texts) {
            $copy = Campaign::create($from->only(['channel', 'objective', 'budget_limit', 'currency', 'landing_url', 'plan', 'target_metric', 'target_value']) + [
                'name' => $name, 'status' => 'planning', 'utm' => ['campaign' => Str::limit(Str::slug($name), 60, '') ?: 'campaign'] + ($from->utm ?? []),
            ]);
            foreach ($texts ? ContentItem::where('campaign_id', $from->id)->whereNotIn('type', ['listing', 'outreach'])->oldest('id')->limit(50)->get() : [] as $item) {
                ContentItem::create($item->only(['product_id', 'type', 'channel', 'title', 'body', 'warnings', 'questions']) + [
                    // A link with the old campaign's name would count for the old campaign.
                    'campaign_id' => $copy->id, 'status' => 'draft', 'created_by' => Audit::userId(), 'meta' => Arr::only($item->meta ?? [], ['brief', 'hashtags', 'image_idea', 'prompt_version']),
                ]);
            }
            Audit::log('campaign.copied', $copy->name, ['from' => $from->name]);

            return $copy;
        });
    }
}
