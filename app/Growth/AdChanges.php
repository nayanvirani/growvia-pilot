<?php

namespace App\Growth;

use App\Approvals\Approvals;
use App\Channels\ChangesAds;
use App\Channels\Channels;
use App\Guard\Rules;
use App\Jobs\SyncChannel;
use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Platform\Features;
use App\Platform\Providers;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;

/** Switches a campaign on or off, or changes its daily budget. Always through an approval, and never more than the limit. */
class AdChanges
{
    public const FROM = ['meta_ads' => 'meta', 'google_ads' => 'google'];

    public function __construct(private TenantContext $context, private Channels $channels, private Approvals $approvals, private Rules $rules) {}

    /** The ad account of this source, when it may be changed from here. */
    public function account(string $source, string $part = 'adchange'): ?ChannelAccount
    {
        $provider = self::FROM[$source] ?? null;
        if (! $provider || ! config("growvia.{$provider}.ads_write") || ! Providers::ready($provider) || ! Features::on($part, $this->context->tenant())) {
            return null;
        }
        $channel = $this->channels->channel($provider);

        return $channel instanceof ChangesAds ? ChannelAccount::where('provider', $provider)->where('status', 'connected')->orderBy('id')->get()->first(fn ($a) => ! empty($a->selected['ads']) && $channel->mayChangeAds($a)) : null;
    }

    /** @return list<string> */
    public function sources(): array
    {
        return array_values(array_filter(array_keys(self::FROM), fn ($s) => $this->account($s) !== null));
    }

    /** @param 'off'|'on'|'budget' $what */
    public function request(string $source, string $campaign, string $what, ?float $budget = null, ?int $userId = null, ?string $reason = null): Approval
    {
        $account = $this->account($source) ?? throw new UserError('This ad account can only be read. Connect it again and allow changes, or change the campaign there.');
        $row = CampaignMetric::where('channel_account_id', $account->id)->where('source', $source)->where('figures->ref', $campaign)->first();
        // A campaign that was just started has no figures yet.
        $new = $row ? null : AdStart::find($source, $campaign);
        if (! $row && $new?->payload['account_id'] !== $account->id) {
            throw new UserError('This campaign was not found. Refresh the page.');
        }
        $name = $row->campaign_name ?? $new->payload['name'];
        if ($this->open($source, $campaign)) {
            throw new UserError('A change for this campaign is already waiting. Decide that one first.');
        }
        $now = $this->guarded($account, fn ($channel) => $channel->readAd($account, $campaign));
        $after = $now;
        if ($what === 'budget') {
            if ($now['budget'] === null) {
                throw new UserError('This campaign has no daily budget of its own, for example because its ad sets have one each. Change it in the ad account.');
            }
            $after['budget'] = round((float) $budget, 2);
            if ($after['budget'] <= 0 || $after['budget'] === round($now['budget'], 2)) {
                throw new UserError('Enter a daily budget that is different from the one now.');
            }
            $this->rules->assertAd($now['budget'], $after['budget']);
        } else {
            $after['on'] = $what === 'on';
            if ($after['on'] === $now['on']) {
                throw new UserError($now['on'] ? 'This campaign is already on.' : 'This campaign is already off.');
            }
        }
        if (($after['on'] && ! $now['on']) || ($after['budget'] ?? 0) > ($now['budget'] ?? 0)) {
            $this->rules->assertStock(AdStart::product($source, $campaign));
        }
        $currency = $row ? $row->figures['currency'] ?? '' : $new->payload['currency'];
        $title = match ($what) {
            'off' => 'Switch off the ad campaign', 'on' => 'Switch on the ad campaign', 'budget' => ($after['budget'] > $now['budget'] ? 'Raise' : 'Lower').' the daily budget'
        };
        $approval = Approval::create(['requested_by' => $userId, 'action_type' => 'change_ad', 'risk' => Rules::WORK['ads'], 'title' => mb_substr("{$title}: {$name}", 0, 250), 'reason' => $reason,
            'payload' => ['source' => $source, 'account_id' => $account->id, 'account' => $account->name, 'campaign' => $campaign, 'name' => $name, 'currency' => $currency, 'what' => $what, 'before' => $now, 'after' => $after]])->refresh();
        Audit::log('approval.requested', $approval->title);
        // The AI may save money alone, if the owner wants that. Spending more, or starting again, is always decided by a person.
        if ($userId === null && ! self::costsMore($approval) && $this->rules->alone($approval)) {
            $this->approvals->decide($approval, true, 'Done by your rules for the AI agent', byRule: true);
        }

        return $approval->refresh();
    }

    public function open(string $source, string $campaign): bool
    {
        return Approval::where('action_type', 'change_ad')->whereIn('status', ['pending', 'approved', 'executing'])->where('payload->source', $source)->where('payload->campaign', $campaign)->exists();
    }

    public static function costsMore(Approval $a): bool
    {
        [$before, $after] = [$a->payload['before'], $a->payload['after']];

        return ($after['on'] && ! $before['on']) || ($after['budget'] ?? 0) > ($before['budget'] ?? 0);
    }

    /** Runs after approval. What was approved counts only as long as the campaign still looks as it did then. */
    public function apply(Approval $approval): void
    {
        $p = $approval->payload;
        $account = ChannelAccount::find($p['account_id']);
        if ($account?->status !== 'connected' || ! $this->account($p['source'])?->is($account)) {
            throw new UserError('The ad account is not connected, or may not be changed from here any more. Nothing was changed.');
        }
        $same = fn (array $a, array $b) => $a['on'] === $b['on'] && ($p['what'] !== 'budget' || abs(($a['budget'] ?? 0) - ($b['budget'] ?? 0)) < 0.01);
        $this->guarded($account, function ($channel) use ($account, $p, $same) {
            $now = $channel->readAd($account, $p['campaign']);
            if (! $same($now, $p['after'])) { // Equal means that an earlier try got through.
                if (! $same($now, $p['before'])) {
                    throw new UserError('Somebody changed this campaign in the meantime, so nothing was done. Look at it there first.');
                }
                if ($p['what'] === 'budget' && ! isset($p['undoes'])) {
                    $this->rules->assertAd((float) $now['budget'], (float) $p['after']['budget']); // The limit may be stricter by now.
                }
                $channel->changeAd($account, $p['campaign'], $p['what'] === 'budget' ? ['budget' => (float) $p['after']['budget']] : ['on' => $p['after']['on']]);
            }
        });
        $approval->update(['original' => isset($p['undoes']) ? null : $p['before']]);
        foreach (CampaignMetric::where('channel_account_id', $account->id)->where('figures->ref', $p['campaign'])->get() as $row) {
            $row->update(['figures' => array_intersect_key($p['after'], ['on' => 1, 'budget' => 1]) + $row->figures]);
        }
        if ($new = AdStart::find($p['source'], $p['campaign'])) {
            $new->update(['payload' => ['stopped' => ! $p['after']['on']] + ($p['what'] === 'budget' ? ['budget' => (float) $p['after']['budget']] : []) + $new->payload]);
        }
        SyncChannel::dispatch($account->id, $account->tenant_id)->delay(now()->addMinutes(2));
    }

    private function guarded(ChannelAccount $account, callable $work): mixed
    {
        $channel = $this->channels->channel($account->provider);
        try {
            return $work($channel);
        } catch (ConnectorException $e) {
            throw $e->type === 'revoked' ? $e : new UserError($e->getMessage());
        }
    }
}
