<?php

namespace App\Channels;

use App\Catalog\ProductPages;
use App\Growth\Ads;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Tenant;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Facades\DB;

/** Marketing accounts: connecting, choosing where to publish, publishing and reading results. */
class Channels
{
    /** Which kind of account publishes which kind of content. */
    public const FOR_TYPE = ['social_caption' => 'meta', 'pin' => 'pinterest', 'email' => 'mailchimp'];

    public function channel(string $provider): Channel
    {
        return match ($provider) {
            'meta' => app(MetaChannel::class), 'google' => app(GoogleChannel::class), 'pinterest' => app(PinterestChannel::class), 'mailchimp' => app(MailchimpChannel::class),
        };
    }

    public function connect(string $provider, string $code, string $redirect): ChannelAccount
    {
        $data = $this->channel($provider)->connect($code, $redirect);
        $account = ChannelAccount::updateOrCreate(['provider' => $provider, 'external_id' => $data['external_id']], $data + ['status' => 'connected', 'last_error' => null] + Trouble::FINE);
        Audit::log('channel.connected', $account->name, ['provider' => $provider]);
        $this->refresh($account);

        return $account;
    }

    /** Reads what the account offers and picks the only choice when there is just one. */
    public function refresh(ChannelAccount $account): bool
    {
        return $this->guarded($account, function () use ($account) {
            $options = $this->channel($account->provider)->options($account);
            $selected = [];
            foreach ($options as $kind => $list) {
                $ids = array_column($list, 'id');
                $chosen = $account->selected[$kind] ?? null;
                $selected[$kind] = in_array($chosen, $ids, true) ? $chosen : (count($ids) === 1 ? $ids[0] : null);
            }
            $account->update(['options' => $options, 'selected' => $selected]);
        });
    }

    public function sync(ChannelAccount $account): bool
    {
        return $this->guarded($account, function () use ($account) {
            $now = now();
            $channel = $this->channel($account->provider);
            $rows = array_map(fn ($r) => ['tenant_id' => $account->tenant_id, 'channel_account_id' => $account->id, 'source' => $r['source'], 'campaign_name' => mb_substr($r['campaign_name'], 0, 250), 'figures' => json_encode($r['figures']), 'created_at' => $now, 'updated_at' => $now], $channel->metrics($account));
            if ($channel instanceof GoogleChannel && ! empty($account->selected['analytics'])) {
                ProductPages::visits($channel->pages($account));
            }
            DB::transaction(function () use ($account, $rows) {
                CampaignMetric::where('channel_account_id', $account->id)->delete();
                foreach (array_chunk($rows, 200) as $chunk) {
                    CampaignMetric::insert($chunk);
                }
                $account->update(['synced_at' => now()]);
            });
            app(Ads::class)->watch(Tenant::findOrFail($account->tenant_id));
        });
    }

    /** The place the owner chose for this kind of content, or null while nothing is connected or chosen. */
    public function defaultDestination(ContentItem $item): ?array
    {
        $provider = self::FOR_TYPE[$item->type] ?? null;
        foreach ($provider ? ChannelAccount::where('provider', $provider)->where('status', 'connected')->get() : [] as $account) {
            if ($target = $account->selected['publish'] ?? null) {
                return $this->destination($item, ['account_id' => $account->id, 'target' => $target]);
            }
        }

        return null;
    }

    /** The approved place, once its account works again. Never another place, because nobody approved that. */
    public function again(array $payload): ?array
    {
        $accounts = ChannelAccount::where('provider', $payload['provider'])->where('status', 'connected')->get();
        $account = $accounts->first(fn ($a) => in_array($payload['target'], array_column($a->options['publish'] ?? [], 'id'), true));
        if (! $account && $accounts->isNotEmpty()) {
            throw new UserError("{$payload['target_name']} is not part of the account you connected. Open the text, choose where to publish and send it again.");
        }

        return $account ? ['account_id' => $account->id, 'account' => $account->name] : null;
    }

    /** Checks a destination and returns it with readable names, so reviewers see where content will go. */
    public function destination(ContentItem $item, array $input): array
    {
        $account = ChannelAccount::where('status', 'connected')->find($input['account_id']) ?? throw new UserError('Choose a connected account.');
        $target = array_find($account->options['publish'] ?? [], fn ($t) => $t['id'] === $input['target']) ?? throw new UserError('Choose where to publish.');
        if (! isset(self::FOR_TYPE[$item->type])) {
            throw new UserError('This kind of text is not published to channels.');
        }
        if (($item->type === 'email') !== ($account->provider === 'mailchimp')) {
            throw new UserError($item->type === 'email' ? 'E-mails can only go to a Mailchimp audience.' : 'Only e-mails can go to Mailchimp.');
        }
        $image = $input['image_url'] ?? $item->meta['image_url'] ?? $item->product?->images[0] ?? null;
        if ($account->provider === 'pinterest' && ! $image) {
            throw new UserError('A Pin needs a photo. Add the address of an image.');
        }

        return ['account_id' => $account->id, 'provider' => $account->provider, 'account' => $account->name, 'target' => $target['id'], 'target_name' => $target['name'], 'link' => $input['link'] ?? $item->meta['link'] ?? $item->product?->url, 'image_url' => $image];
    }

    public function publish(array $payload): ?string
    {
        $account = ChannelAccount::find($payload['account_id']);
        if ($account?->status !== 'connected') {
            throw new ConnectorException('The account is no longer connected. Connect it again first.', 'revoked');
        }
        Providers::assertReady($account->provider);
        try {
            return $this->channel($account->provider)->publish($account, $payload);
        } catch (ConnectorException $e) {
            $this->failed($account, $e);
            // Without an answer the post may still exist, and trying again could publish it twice.
            throw $e->type === 'retryable' ? new ConnectorException("{$e->getMessage()} It may be online anyway. Look at {$payload['target_name']} before you try again.", $e->type) : $e;
        }
    }

    /** What each source reports for campaigns of this name, for the last 30 days. */
    public static function results(?string $name = null): array
    {
        return CampaignMetric::when($name, fn ($q) => $q->whereRaw('LOWER(campaign_name) = ?', [mb_strtolower($name)]))->latest('id')->limit(200)->get(['id', 'source', 'campaign_name', 'figures', 'created_at'])->all();
    }

    private function guarded(ChannelAccount $account, callable $work): bool
    {
        try {
            Providers::assertReady($account->provider);
            $work();
            $account->update(['status' => 'connected', 'last_error' => null]);
            Trouble::over($account, Providers::name($account->provider), "/connect/{$account->provider}");

            return true;
        } catch (ConnectorException $e) {
            $this->failed($account, $e);
            Trouble::began($account);
        } catch (UserError $e) {
            $account->update(['last_error' => $e->getMessage()]);
        }

        return false;
    }

    private function failed(ChannelAccount $account, ConnectorException $e): void
    {
        $account->update(['last_error' => $e->getMessage()] + ($e->type === 'revoked' ? ['status' => 'needs_reconnect'] : []));
        if ($e->type === 'revoked') {
            Trouble::tell($account, Providers::name($account->provider)." needs to be connected again: {$account->name}", "/connect/{$account->provider}");
        }
    }
}
