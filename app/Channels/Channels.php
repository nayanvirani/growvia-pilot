<?php

namespace App\Channels;

use App\Catalog\ProductPages;
use App\Contacts\GroupMails;
use App\Contacts\MailHealth;
use App\Growth\Ads;
use App\Growth\SearchWords;
use App\Growth\TiredAds;
use App\Jobs\SyncChannel;
use App\Models\AdWord;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Tenant;
use App\Platform\Providers;
use App\Platform\Trouble;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Marketing accounts: connecting, choosing where to publish, publishing and reading results. */
class Channels
{
    /** Which accounts a kind of content goes to by itself. The first one is the usual one. */
    public const FOR_TYPE = ['social_caption' => ['meta', 'linkedin'], 'pin' => ['pinterest'], 'email' => self::EMAIL, 'video_script' => ['youtube']];

    /** Accounts for posts. A person may choose any of them for a post or a Pin. */
    public const POSTS = ['meta', 'pinterest', 'linkedin'];

    /** Accounts that send e-mails. */
    public const EMAIL = ['mailchimp', 'klaviyo'];

    public function channel(string $provider): Channel
    {
        return match ($provider) {
            'meta' => app(MetaChannel::class), 'google' => app(GoogleChannel::class), 'pinterest' => app(PinterestChannel::class), 'mailchimp' => app(MailchimpChannel::class), 'klaviyo' => app(KlaviyoChannel::class),
            'linkedin' => app(LinkedInChannel::class), 'youtube' => app(YouTubeChannel::class), 'hubspot' => app(HubSpotChannel::class), 'amazonads' => app(AmazonAdsChannel::class),
        };
    }

    public function mailer(string $provider): Channel&SendsToGroups
    {
        $channel = $this->channel($provider);

        return $channel instanceof SendsToGroups ? $channel : throw new UserError('E-mails can only go to an audience in Mailchimp or Klaviyo.');
    }

    /** The account and the audience the owner chose for e-mails. @return array{ChannelAccount, array{id: string, name: string}}|null */
    public function sender(): ?array
    {
        foreach (ChannelAccount::whereIn('provider', self::EMAIL)->where('status', 'connected')->orderBy('id')->get() as $account) {
            if ($target = array_find($account->options['publish'] ?? [], fn ($t) => $t['id'] === ($account->selected['publish'] ?? null))) {
                return [$account, $target];
            }
        }

        return null;
    }

    /** Whether the app itself publishes this text. A video script goes out only together with its film. */
    public static function goesOut(ContentItem $item): bool
    {
        return isset(self::FOR_TYPE[$item->type]) && ($item->type !== 'video_script' || isset($item->meta['video']['file']));
    }

    /** @return list<string> Accounts a person may choose for this kind of text */
    public static function allowed(string $type): array
    {
        return in_array($type, ['social_caption', 'pin'], true) ? self::POSTS : self::FOR_TYPE[$type] ?? [];
    }

    /** The account a text of this kind would use: a connected one, or the first that is switched on. */
    public static function usual(string $type): ?string
    {
        $all = self::FOR_TYPE[$type] ?? [];

        return ChannelAccount::whereIn('provider', $all)->orderByRaw("CASE WHEN status = 'connected' THEN 0 ELSE 1 END")->orderBy('id')->value('provider') ?? array_find($all, Providers::ready(...)) ?? $all[0] ?? null;
    }

    public function connect(string $provider, string $code, string $redirect, string $verifier = '', ?string $country = null): ChannelAccount
    {
        $channel = $this->channel($provider);
        $data = ($channel instanceof AmazonAdsChannel ? $channel->in($country) : $channel)->connect($code, $redirect, $verifier);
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
            if ($channel instanceof AmazonAdsChannel && ! $channel->ready($account)) {
                // Amazon needs some minutes. Until then the figures of the last time stay.
                Cache::add("amazonads:{$account->id}", true, 240) && SyncChannel::dispatch($account->id, $account->tenant_id)->delay(300);

                return;
            }
            $rows = array_map(fn ($r) => ['tenant_id' => $account->tenant_id, 'channel_account_id' => $account->id, 'source' => $r['source'], 'campaign_name' => mb_substr($r['campaign_name'], 0, 250), 'figures' => json_encode($r['figures']), 'created_at' => $now, 'updated_at' => $now], $channel->metrics($account));
            if ($channel instanceof ShowsResults) {
                rescue(fn () => app(Social::class)->figures($account, $channel)); // An extra: publishing works without it.
            }
            if ($channel instanceof GoogleChannel && ! empty($account->selected['analytics'])) {
                ProductPages::visits($channel->pages($account));
                rescue(fn () => $account->update(['funnel' => $channel->funnel($account)])); // An extra: the other figures count without it.
                rescue(fn () => $account->update(['origins' => $channel->origins($account)]));
            }
            if ($channel instanceof GoogleChannel && config('growvia.google.search') && ! empty($account->selected['search'])) {
                app(SearchWords::class)->save($account, $channel->searches($account));
            }
            if (! empty($account->selected['ads']) && ($channel instanceof AmazonAdsChannel || $channel instanceof GoogleChannel && config('growvia.google.ads'))) {
                // An extra: the figures above count also when Google refuses this one.
                rescue(function () use ($account, $channel) {
                    $words = array_map(fn ($w) => $w + ['tenant_id' => $account->tenant_id, 'channel_account_id' => $account->id], $channel->adWords($account));
                    DB::transaction(function () use ($account, $words) {
                        AdWord::where('channel_account_id', $account->id)->delete();
                        AdWord::insert($words);
                    });
                });
            }
            if ($channel instanceof StartsAds && ! empty($account->selected['ads']) && ($account->provider !== 'google' || config('growvia.google.ads'))) {
                rescue(fn () => $account->update(['advice' => $channel->advice($account)])); // An extra, too.
            }
            DB::transaction(function () use ($account, $channel, $rows) {
                CampaignMetric::where('channel_account_id', $account->id)->delete();
                foreach (array_chunk($rows, 200) as $chunk) {
                    CampaignMetric::insert($chunk);
                }
                TiredAds::keep(array_map(fn ($r) => ['figures' => json_decode($r['figures'], true)] + $r, $rows), $account->tenant_id);
                $channel instanceof AmazonAdsChannel && $this->instead($rows);
                $account->update(['synced_at' => now(), 'reports' => null]);
            });
            if ($channel instanceof SendsToGroups) {
                rescue(fn () => MailHealth::warn());
            }
            if ($channel instanceof Talks) {
                app(Social::class)->read($account, $channel);
            }
            app(Ads::class)->watch(Tenant::findOrFail($account->tenant_id));
        });
    }

    /** Uploaded Amazon ads of the same currency would count a second time. */
    private function instead(array $rows): void
    {
        $now = array_unique(array_map(fn ($r) => json_decode($r['figures'], true)['currency'], $rows));
        CampaignMetric::destroy(CampaignMetric::where('source', 'amazon_ads')->whereNotNull('store_id')->get(['id', 'figures'])->filter(fn ($m) => in_array($m->figures['currency'] ?? null, $now, true))->modelKeys());
    }

    /** The place the owner chose for this kind of content, or null while nothing is connected or chosen. */
    public function defaultDestination(ContentItem $item): ?array
    {
        $providers = self::FOR_TYPE[$item->type] ?? [];
        $accounts = ChannelAccount::whereIn('provider', $providers)->where('status', 'connected')->orderBy('id')->get()->sortBy(fn ($a) => array_search($a->provider, $providers, true));
        foreach ($accounts as $account) {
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
        if (! self::goesOut($item)) {
            throw new UserError('This kind of text is not published to channels.');
        }
        if (! in_array($account->provider, self::allowed($item->type), true)) {
            throw new UserError($item->type === 'email' ? 'E-mails can only go to an audience in Mailchimp or Klaviyo.' : 'This kind of text cannot go to '.Providers::name($account->provider).'.');
        }
        $image = $input['image_url'] ?? $item->meta['image_url'] ?? $item->product?->images[0] ?? null;
        if ($account->provider === 'pinterest' && ! $image) {
            throw new UserError('A Pin needs a photo. Add the address of an image.');
        }

        if ($instagram = str_starts_with($target['id'], 'ig:')) {
            self::assertInstagram($item, $image);
        }

        return ['account_id' => $account->id, 'provider' => $account->provider, 'account' => $account->name, 'target' => $target['id'], 'target_name' => $target['name'], 'link' => $instagram ? null : $input['link'] ?? $item->meta['link'] ?? $item->product?->url, 'image_url' => $image];
    }

    private static function assertInstagram(ContentItem $item, ?string $image): void
    {
        $tags = $item->meta['hashtags'] ?? [];
        $problem = match (true) {
            ! $image => 'A post on Instagram needs a photo. Add one in the text first.',
            (bool) preg_match('/\.(png|webp|gif|avif|svg)$/i', (string) parse_url($image, PHP_URL_PATH)) => 'Instagram accepts only JPEG photos. Press “Make a picture” or upload a JPEG.',
            mb_strlen(trim($item->body."\n\n".implode(' ', $tags))) > 2200 => 'A text on Instagram can have at most 2,200 characters.',
            preg_match_all('/#[\p{L}\p{N}_]+/u', $item->body.' '.implode(' ', $tags)) > 30 => 'Instagram allows at most 30 hashtags.',
            default => null,
        };
        $problem && throw new UserError($problem);
    }

    public function publish(array $payload): ?string
    {
        $account = ChannelAccount::find($payload['account_id']);
        if ($account?->status !== 'connected') {
            throw new ConnectorException('The account is no longer connected. Connect it again first.', 'revoked');
        }
        Providers::assertReady($account->provider);
        try {
            return isset($payload['group']) ? app(GroupMails::class)->send($this->mailer($account->provider), $account, $payload) : $this->channel($account->provider)->publish($account, $payload);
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
