<?php

namespace App\Growth;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Channels\Channels;
use App\Channels\StartsAds;
use App\Guard\Rules;
use App\Jobs\SyncChannel;
use App\Models\Approval;
use App\Models\CampaignMetric;
use App\Models\ChannelAccount;
use App\Models\Product;
use App\Models\Tenant;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A new ad campaign for one product. Only a person asks for it, only a person approves it, it always has an
 * end date, and it must fit into the amount the owner planned for 30 days.
 */
class AdStart
{
    /** Code => name, number at Google (ISO 3166), and whether the European rules for ads apply. */
    public const COUNTRIES = [
        'IN' => ['India', 356, false], 'US' => ['United States', 840, false], 'GB' => ['United Kingdom', 826, false], 'CA' => ['Canada', 124, false], 'AU' => ['Australia', 36, false], 'NZ' => ['New Zealand', 554, false],
        'AE' => ['United Arab Emirates', 784, false], 'SA' => ['Saudi Arabia', 682, false], 'MY' => ['Malaysia', 458, false], 'ZA' => ['South Africa', 710, false], 'LK' => ['Sri Lanka', 144, false], 'NP' => ['Nepal', 524, false], 'BD' => ['Bangladesh', 50, false],
        'DE' => ['Germany', 276, true], 'AT' => ['Austria', 40, true], 'CH' => ['Switzerland', 756, false], 'FR' => ['France', 250, true], 'BE' => ['Belgium', 56, true], 'NL' => ['Netherlands', 528, true], 'IT' => ['Italy', 380, true], 'ES' => ['Spain', 724, true], 'PT' => ['Portugal', 620, true],
        'IE' => ['Ireland', 372, true], 'PL' => ['Poland', 616, true], 'SE' => ['Sweden', 752, true], 'DK' => ['Denmark', 208, true], 'FI' => ['Finland', 246, true], 'NO' => ['Norway', 578, false], 'JP' => ['Japan', 392, false], 'MX' => ['Mexico', 484, false], 'BR' => ['Brazil', 76, false],
    ];

    /** Longest texts the two places take. */
    public const LONG = ['headline' => 30, 'description' => 90, 'text' => 500, 'title' => 40, 'word' => 80];

    public const DAYS = 90;

    public function __construct(private TenantContext $context, private Channels $channels, private AdChanges $changes, private Rules $rules, private AiRouter $ai, private Prompts $prompts) {}

    /** @return list<string> Places where a campaign can be started from here */
    public function sources(): array
    {
        return array_values(array_filter(array_keys(AdChanges::FROM), fn ($s) => $this->account($s) !== null));
    }

    private function account(string $source): ?ChannelAccount
    {
        return $this->changes->account($source, 'adstart');
    }

    public function options(Tenant $tenant): array
    {
        $plan = $tenant->ads['budget'] ?? null;
        $places = [];
        foreach ($this->sources() as $source) {
            $account = $this->account($source);
            $currency = rescue(fn () => $this->currency($account), null, false);
            $places[] = ['source' => $source, 'account' => collect($account->options['ads'] ?? [])->firstWhere('id', $account->selected['ads'])['name'] ?? $account->name, 'currency' => $currency, 'missing' => match (true) {
                $currency === null => 'The currency of this ad account could not be read. Open Integrations and refresh the list.',
                $source === 'meta_ads' && empty($account->options['publish']) => 'Meta shows every ad in the name of a Facebook Page, and no Page is shared yet. Connect again and tick your Page.',
                $plan === null => 'Say first what you want to spend in 30 days. The form is at the bottom of the Ads page.',
                $plan['currency'] !== $currency => "Your plan is in {$plan['currency']}, and this ad account pays in {$currency}. Change the plan at the bottom of the Ads page.",
                default => null,
            }];
        }

        return ['places' => $places, 'plan' => $plan, 'left' => $plan ? $this->left($plan) : null, 'days' => self::DAYS, 'payer' => $tenant->name, 'countries' => array_map(fn ($code, $c) => ['code' => $code, 'name' => $c[0], 'eu' => $c[2]], array_keys(self::COUNTRIES), self::COUNTRIES)];
    }

    private function currency(ChannelAccount $account): ?string
    {
        $channel = $this->channels->channel($account->provider);

        return $channel instanceof StartsAds ? Cache::remember("adcurrency:{$account->id}:{$account->selected['ads']}", 86400, fn () => $channel->adCurrency($account)) : null;
    }

    /** What is not yet taken of the planned amount: by ads that run, and by campaigns that wait or just started. */
    private function left(array $plan, ?int $except = null): float
    {
        $rows = CampaignMetric::ads()->filter(fn ($m) => ($m->figures['currency'] ?? '') === $plan['currency'] && ($m->figures['on'] ?? true));
        $taken = $rows->sum(fn ($m) => match (true) {
            isset($m->figures['to']) => $m->figures['spend'] ?? 0, // An uploaded report knows no daily budget.
            ($m->figures['budget'] ?? null) !== null => $m->figures['budget'] * 30,
            default => ($m->figures['week_spend'] ?? 0) * 30 / 7,
        });
        $known = $rows->pluck('figures.ref')->filter()->all();
        foreach ($this->recent(['pending', 'approved', 'executing', 'executed', 'failed'])->reject(fn ($a) => $a->id === $except) as $a) {
            $p = $a->payload;
            if ($p['currency'] !== $plan['currency'] || ($p['stopped'] ?? false) || ($a->status === 'failed' && empty($p['tried'])) || in_array($p['campaign'] ?? '', $known, true)) {
                continue;
            }
            $taken += self::month($p['budget'], $p['until']);
        }

        return round(max(0, $plan['amount'] - $taken), 2);
    }

    /** @param list<string> $status */
    private function recent(array $status): Collection
    {
        return Approval::where('action_type', 'start_ad')->whereIn('status', $status)->where('created_at', '>=', now()->subDays(self::DAYS + 30))->latest('id')->limit(100)->get()->filter(fn ($a) => $a->payload['until'] >= now()->toDateString())->values();
    }

    private static function runs(string $until): int
    {
        return max(0, (int) CarbonImmutable::today()->diffInDays(CarbonImmutable::parse($until)) + 1);
    }

    /** The most it costs in the next 30 days. */
    private static function month(float $budget, string $until): float
    {
        return round($budget * min(30, self::runs($until)), 2);
    }

    /** Campaigns started from here that are not over. They show no figures before the first visitor comes. */
    public function started(): array
    {
        return $this->recent(['executed'])->filter(fn ($a) => ! empty($a->payload['campaign']))->map(fn ($a) => array_intersect_key($a->payload, array_flip(['source', 'campaign', 'name', 'currency', 'budget', 'until'])) + ['id' => $a->id, 'on' => empty($a->payload['stopped']), 'at' => $a->executed_at])->values()->all();
    }

    /** Words for the ad, as a start. The person changes them before anything is asked for. */
    public function texts(Product $product, string $source, string $country): array
    {
        $this->assertProduct($product);
        $d = $this->ai->run($this->prompts->adTexts($product, $source === 'google_ads', self::COUNTRIES[$country][0]))->data;
        $fit = fn (array $list, int $long, int $most) => array_slice(array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $list), fn ($t) => $t !== '' && mb_strlen($t) <= $long))), 0, $most);

        return $source === 'google_ads'
            ? ['headlines' => $fit($d['headlines'], self::LONG['headline'], 10), 'descriptions' => $fit($d['descriptions'], self::LONG['description'], 4), 'words' => $fit(array_map(self::word(...), $d['words']), self::LONG['word'], 15)]
            : ['text' => Str::limit(trim($d['text']), self::LONG['text'] - 3), 'title' => Str::limit(trim($d['title']), self::LONG['title'] - 3)];
    }

    /** Google refuses most signs in a keyword. */
    private static function word(string $word): string
    {
        return mb_strtolower(trim(preg_replace('/[^\p{L}\p{M}\p{N}\s\'&.-]+|\s+/u', ' ', $word)));
    }

    private function assertProduct(Product $p): void
    {
        $this->rules->assertStock($p);
        match (true) {
            ! str_starts_with((string) $p->url, 'https://') => throw new UserError('This product has no page of your own shop, so an ad could not lead anywhere. Choose a product of your connected shop.'),
            $p->status !== 'active' => throw new UserError('This product is not for sale in your shop right now.'),
            default => null,
        };
    }

    public function request(array $d, int $userId): Approval
    {
        $account = $this->account($d['source']) ?? throw new UserError('A campaign cannot be started in this ad account. Connect it again and allow changes.');
        $product = Product::findOrFail($d['product']);
        $this->assertProduct($product);
        $google = $d['source'] === 'google_ads';
        $currency = $this->guarded(fn () => $this->currency($account)) ?? throw new UserError('The currency of this ad account could not be read. Open Integrations and refresh the list.');
        $place = $google ? null : $this->page($account);
        $image = $google ? null : array_find($product->images ?? [], fn ($i) => is_string($i) && str_starts_with($i, 'https://'));
        if (! $google && ! $image) {
            throw new UserError('This product has no photo that Meta can open. Add one in your shop first.');
        }
        $eu = self::COUNTRIES[$d['country']][2];
        if ($eu && ! $google && trim($d['payer'] ?? '') === '') {
            throw new UserError('In this country Meta shows who pays for the ad. Enter the name of your business.');
        }
        $ad = $google ? [
            'headlines' => $this->lines($d['headlines'] ?? [], 3, 'headline', 'Write at least 3 different headlines.'), 'descriptions' => $this->lines($d['descriptions'] ?? [], 2, 'description', 'Write at least 2 different descriptions.'),
            'words' => $this->lines(array_map(self::word(...), $d['words'] ?? []), 1, 'word', 'Write at least one search word.'),
        ] : ['text' => trim($d['text'] ?? ''), 'title' => trim($d['title'] ?? ''), 'image_url' => $image, 'page' => $place['id'], 'page_name' => $place['name'], 'payer' => $eu ? trim($d['payer']) : null];
        if (! $google && ($ad['text'] === '' || $ad['title'] === '')) {
            throw new UserError('Write the text and the headline of the ad.');
        }
        $budget = round((float) $d['budget'], 2);
        $key = (string) Str::uuid();
        $name = Str::limit(trim(preg_replace('/[^\p{L}\p{M}\p{N}\s.,-]+|\s+/u', ' ', $product->title)), 60, '').' '.now()->format('Y-m-d').' '.substr($key, 0, 6);
        $link = $product->url.(str_contains($product->url, '?') ? '&' : '?').http_build_query(['utm_source' => $google ? 'google' : 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => Str::slug($name)]);

        // One after the other, so that two requests cannot both take the last of the plan.
        return Cache::lock("adstart:{$this->context->id()}", 20)->block(10, function () use ($d, $account, $product, $currency, $ad, $budget, $key, $name, $link, $userId) {
            $this->assertFits($budget, $d['until'], $currency);
            $approval = Approval::create(['requested_by' => $userId, 'action_type' => 'start_ad', 'risk' => Rules::WORK['ads'], 'title' => mb_substr('Start an ad on '.CampaignMetric::from($d['source']).": {$product->title}", 0, 250),
                'payload' => $ad + ['source' => $d['source'], 'account_id' => $account->id, 'ad_account' => $account->selected['ads'], 'account' => $account->name, 'product_id' => $product->id, 'name' => $name, 'link' => $link, 'country' => $d['country'], 'country_name' => self::COUNTRIES[$d['country']][0], 'currency' => $currency, 'budget' => $budget, 'until' => $d['until'], 'most' => round($budget * self::runs($d['until']), 2), 'key' => $key]])->refresh();
            Audit::log('approval.requested', $approval->title);

            return $approval;
        });
    }

    /** @return list<string> */
    private function lines(array $list, int $least, string $kind, string $few): array
    {
        $list = array_values(array_intersect_key($list = array_filter(array_map(fn ($t) => trim((string) $t), $list), fn ($t) => $t !== ''), array_unique(array_map(mb_strtolower(...), $list))));
        foreach ($list as $line) {
            if (mb_strlen($line) > self::LONG[$kind]) {
                throw new UserError("“{$line}” is too long. Google takes at most ".self::LONG[$kind].' characters here.');
            }
        }

        return count($list) >= $least ? $list : throw new UserError($few);
    }

    /** The Facebook Page in whose name the ad is shown. */
    private function page(ChannelAccount $account): array
    {
        $pages = collect($account->options['publish'] ?? [])->reject(fn ($p) => str_starts_with($p['id'], 'ig:'));
        $chosen = (string) ($account->selected['publish'] ?? '');
        $chosen = str_starts_with($chosen, 'ig:') ? last(explode(':', $chosen)) : $chosen;

        return $pages->firstWhere('id', $chosen) ?? $pages->first() ?? throw new UserError('Meta shows every ad in the name of a Facebook Page, and no Page is shared yet. Connect again and tick your Page.');
    }

    private function assertFits(float $budget, string $until, string $currency, ?int $except = null): void
    {
        if ($problem = $this->problem($budget, $until, $currency, $except)) {
            throw new UserError($problem);
        }
    }

    private function problem(float $budget, string $until, string $currency, ?int $except = null): ?string
    {
        $plan = Tenant::findOrFail($this->context->id())->ads['budget'] ?? null;
        $n = fn (float $v) => $currency.' '.number_format($v, fmod($v, 1) ? 2 : 0);

        return match (true) {
            $plan === null => 'Say first what you want to spend in 30 days. The form is at the bottom of the Ads page.',
            $plan['currency'] !== $currency => "Your plan is in {$plan['currency']}, and this ad account pays in {$currency}.",
            self::runs($until) < 1 => 'The last day of this campaign has passed. Ask for a new one.',
            ($cost = self::month($budget, $until)) > ($left = $this->left($plan, $except)) => "This needs up to {$n($cost)} in the next 30 days. Of your plan, {$n($left)} is left. Lower the daily budget, or change the plan on the Ads page.",
            default => null,
        };
    }

    /** What a reviewer reads next to the decision. */
    public function note(Approval $a): array
    {
        $p = $a->payload;
        $problem = $this->problem($p['budget'], $p['until'], $p['currency'], $a->id);

        return ['inside' => $problem === null, 'text' => $problem ?? 'It fits into the amount you planned for 30 days. A campaign is never started without a person.'];
    }

    /** Runs after approval. */
    public function apply(Approval $approval): void
    {
        $p = $approval->payload;
        $account = ChannelAccount::find($p['account_id']);
        if ($account?->status !== 'connected' || ! $this->account($p['source'])?->is($account) || $account->selected['ads'] !== $p['ad_account']) {
            throw new UserError('This ad account is not connected, or another one was chosen since then. Nothing was started.');
        }
        $this->assertProduct(Product::find($p['product_id']) ?? throw new UserError('The product no longer exists. Nothing was started.'));
        $this->assertFits($p['budget'], $p['until'], $p['currency'], $approval->id);
        $channel = $this->channels->channel($account->provider);
        // From here on money may be spent, even when the answer gets lost.
        $approval->update(['payload' => ['tried' => true] + $p]);
        $id = $this->guarded(function () use ($channel, $account, $approval, $p) {
            try {
                return $channel->startAd($account, $p, $p['key']);
            } catch (ConnectorException $e) {
                // A clear no means that nothing runs, so the plan gets its amount back.
                $e->type === 'retryable' || $approval->update(['payload' => $p]);
                throw $e;
            }
        });
        $approval->update(['payload' => ['campaign' => $id] + $approval->payload]);
        SyncChannel::dispatch($account->id, $account->tenant_id)->delay(now()->addMinutes(10));
    }

    private function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (ConnectorException $e) {
            throw $e->type === 'revoked' ? $e : new UserError($e->getMessage());
        }
    }

    /** The product of a campaign that was started from here. Null for one made in the ad account. */
    public static function product(string $source, string $campaign): ?Product
    {
        $id = self::find($source, $campaign)?->payload['product_id'] ?? null;

        return $id ? Product::find($id) : null;
    }

    /** Asks to switch off running campaigns whose product is nearly gone. Once a week for each, also after a no. */
    public function watchStock(): void
    {
        foreach ($this->recent(['executed']) as $a) {
            $p = $a->payload;
            $why = empty($p['campaign']) ? null : $this->rules->stock(Product::find($p['product_id']));
            $asked = fn () => Approval::where('action_type', 'change_ad')->where('created_at', '>', now()->subDays(7))->where('payload->source', $p['source'])->where('payload->campaign', $p['campaign'])->where('payload->what', 'off')->exists();
            if (! $why || $asked()) {
                continue;
            }
            try {
                $this->changes->request($p['source'], $p['campaign'], 'off', reason: "{$why} The ad still costs money every day.");
            } catch (UserError) {
                // It is off already, or the account cannot be changed from here.
            }
        }
    }

    public static function find(string $source, string $campaign): ?Approval
    {
        return Approval::where('action_type', 'start_ad')->where('status', 'executed')->where('payload->source', $source)->where('payload->campaign', $campaign)->first();
    }
}
