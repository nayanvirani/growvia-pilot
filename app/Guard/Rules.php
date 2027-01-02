<?php

namespace App\Guard;

use App\Agent\Agent;
use App\Catalog\Prices;
use App\Channels\Channels;
use App\Growth\AdStart;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Platform\Features;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * What the AI may do in a workspace. Approvals, the agent, automations and the scheduler all ask here, so a
 * rule or a limit cannot be passed by one of them. Refunds, cancellations and deleting are not in the list,
 * because no code for the AI to do them exists.
 */
class Rules
{
    /** Kind of work => risk: 1 low, 2 medium, 3 high. */
    public const WORK = ['research' => 1, 'drafts' => 1, 'posts' => 2, 'emails' => 3, 'listings' => 3, 'prices' => 3, 'ads' => 3, 'crm' => 2, 'messages' => 3];

    public const DEFAULTS = ['research' => 'do', 'drafts' => 'do', 'posts' => 'ask', 'emails' => 'ask', 'listings' => 'ask', 'prices' => 'ask', 'ads' => 'ask', 'crm' => 'ask', 'messages' => 'ask'];

    public const LIMITS = ['price_change' => 15, 'margin' => 10, 'ads_up' => 20, 'posts_day' => 5, 'emails_week' => 2, 'stock_min' => 0, 'quiet_from' => null, 'quiet_to' => null];

    public function __construct(private TenantContext $context) {}

    /** do, ask or never. Work that customers see is only done alone when the owner chose that and the plan allows it. */
    public function may(string $kind): string
    {
        $rules = Agent::rules($tenant = $this->context->tenant());
        $wish = $rules['work'][$kind];
        $alone = $rules['mode'] === 'autopost' && Features::on('alone', $tenant);

        return $wish === 'do' && self::WORK[$kind] > 1 && ! $alone ? 'ask' : $wish;
    }

    public static function kind(Approval $approval): string
    {
        return match ($approval->action_type) {
            'publish_product', 'restore_product' => 'listings', 'change_price' => 'prices', 'change_ad', 'start_ad' => 'ads', 'update_crm' => 'crm', 'send_outreach', 'answer_social' => 'messages',
            'publish_channel' => in_array($approval->needs, Channels::EMAIL, true) ? 'emails' : 'posts', default => 'drafts',
        };
    }

    private function limits(): array
    {
        return Agent::rules($this->context->tenant())['limits'];
    }

    /* ---------- stop everything ---------- */

    /** Read from the database each time: a worker may be in the middle of long work when somebody presses stop. */
    public function stopped(): bool
    {
        return config('growvia.stopped') || Tenant::whereKey($this->context->id())->whereNotNull('stopped_at')->exists();
    }

    public function assertRunning(): void
    {
        if ($this->stopped()) {
            throw new Stopped(config('growvia.stopped') ? 'Your provider has paused all AI work for a moment. Nothing is lost, and it goes on later.' : 'Everything is stopped. An owner can start it again under AI Agent, What it may do.');
        }
    }

    /* ---------- limits ---------- */

    /** The first moment this may go out: now, or later because of quiet hours or the limit for a day or a week. */
    public function slot(Approval $approval): CarbonImmutable
    {
        $limits = $this->limits();
        $now = $at = CarbonImmutable::now($this->context->tenant()->timezone);
        $email = self::kind($approval) === 'emails';
        $sent = fn () => Approval::where('action_type', 'publish_channel')->whereKeyNot($approval->id)->whereIn('status', ['executed', 'executing'])
            ->when($email, fn ($q) => $q->whereIn('needs', Channels::EMAIL)->where('payload->target', $approval->payload['target'] ?? null), fn ($q) => $q->where(fn ($w) => $w->whereNotIn('needs', Channels::EMAIL)->orWhereNull('needs')));
        if ($email) {
            $week = $sent()->where('updated_at', '>', $now->subDays(7)->utc())->orderByDesc('updated_at')->limit(max(1, $limits['emails_week']))->pluck('updated_at');
            if ($week->count() >= max(1, $limits['emails_week'])) {
                $at = CarbonImmutable::parse($week->last())->setTimezone($now->timezone)->addDays(7)->addMinute();
            }
        } elseif ($sent()->where('updated_at', '>=', $now->startOfDay()->utc())->count() >= max(1, $limits['posts_day'])) {
            $at = $now->addDay(); // The same time tomorrow. It is checked again then.
        }

        return $this->afterQuiet($at, $limits);
    }

    /** Whether nothing may go out at this hour. */
    public function quiet(): bool
    {
        $now = CarbonImmutable::now($this->context->tenant()->timezone);

        return $this->afterQuiet($now, $this->limits())->gt($now);
    }

    /** The same moment, or the end of the quiet hours it lies in. */
    public function afterQuietHours(CarbonImmutable $at): CarbonImmutable
    {
        return $this->afterQuiet($at, $this->limits());
    }

    public function emailsAWeek(): int
    {
        return max(1, (int) $this->limits()['emails_week']);
    }

    private function afterQuiet(CarbonImmutable $at, array $limits): CarbonImmutable
    {
        [$from, $to] = [$limits['quiet_from'], $limits['quiet_to']];
        if (! $from || ! $to || $from === $to) {
            return $at;
        }
        $time = $at->format('H:i');
        $quiet = $from < $to ? $time >= $from && $time < $to : $time >= $from || $time < $to;
        if (! $quiet) {
            return $at;
        }
        $end = $at->setTimeFromTimeString($to);

        return $end->lte($at) ? $end->addDay() : $end;
    }

    /** Refuses a price outside the limits, whoever asks for it. */
    public function assertPrice(Product $product, float $new): void
    {
        if ($problem = $this->price($product, (float) $product->price, $new)['problem']) {
            throw new UserError($problem);
        }
    }

    /** Why a product should not be advertised right now: sold out, or fewer pieces than the owner wants. */
    public function stock(?Product $product): ?string
    {
        $least = (int) $this->limits()['stock_min'];

        return match (true) {
            $product?->stock === null => null,
            $product->stock <= 0 => 'This product is sold out.',
            $product->stock < $least => "Only {$product->stock} of this product are in stock. Your limit is {$least}.",
            default => null,
        };
    }

    public function assertStock(?Product $product): void
    {
        if ($problem = $this->stock($product)) {
            throw new UserError("{$problem} An ad for it would only cost money.");
        }
    }

    /** Refuses a daily budget that grows faster than the owner wants. */
    public function assertAd(float $old, float $new): void
    {
        if ($problem = $this->ad($old, $new)) {
            throw new UserError($problem);
        }
    }

    /** By how much percent a daily budget may go up at once. */
    public function adLimit(): float
    {
        return (float) $this->limits()['ads_up'];
    }

    private function ad(float $old, float $new): ?string
    {
        $up = $old > 0 ? round(100 * ($new - $old) / $old, 1) : 100.0;
        $limit = $this->limits()['ads_up'];

        return $up > $limit ? "This raises the daily budget by {$up}%. Your limit is {$limit}% at a time." : null;
    }

    /** @return array{problem: ?string, change: float, margin: ?float} */
    public function price(Product $product, float $old, float $new): array
    {
        $limits = $this->limits();
        $change = $old > 0 ? round(100 * ($new - $old) / $old, 1) : 0.0;
        $margin = Prices::check($product->replicate()->fill(['price' => $new]), Prices::rules($this->context->tenant()))['margin'] ?? null;

        return ['change' => $change, 'margin' => $margin, 'problem' => match (true) {
            abs($change) > $limits['price_change'] => "This changes the price by {$change}%. Your limit is {$limits['price_change']}%.",
            $margin !== null && $margin < $limits['margin'] => "Only {$margin}% of this price would stay for you. Your lowest margin is {$limits['margin']}%.",
            default => null,
        }];
    }

    /** What a reviewer reads next to the decision. Null when no limit belongs to this kind of work. */
    public function note(Approval $approval): ?array
    {
        $limits = $this->limits();
        $kind = self::kind($approval);
        if ($kind === 'prices') {
            $product = Product::find($approval->payload['product_id']);
            $problem = $product ? $this->price($product, (float) $approval->payload['before'], (float) $approval->payload['after'])['problem'] : null;

            return ['inside' => $problem === null, 'text' => $problem ?? "You allow price changes up to {$limits['price_change']}% and a margin of at least {$limits['margin']}%."];
        }
        if ($approval->action_type === 'start_ad') {
            return app(AdStart::class)->note($approval);
        }
        if ($kind === 'ads') {
            $p = $approval->payload;
            $problem = $p['what'] === 'budget' ? $this->ad((float) $p['before']['budget'], (float) $p['after']['budget']) : null;

            return ['inside' => $problem === null, 'text' => $problem ?? "You allow raising a daily budget by up to {$limits['ads_up']}% at a time. Switching off and lowering is always possible."];
        }
        if ($kind === 'posts' || $kind === 'emails') {
            $quiet = $limits['quiet_from'] && $limits['quiet_to'] ? " Nothing goes out between {$limits['quiet_from']} and {$limits['quiet_to']}." : '';

            if ($problem = $this->stock($approval->contentItem?->product)) {
                return ['inside' => false, 'text' => "{$problem} Think about waiting until there is more."];
            }

            return ['inside' => true, 'text' => ($kind === 'posts' ? "You allow {$limits['posts_day']} posts a day. More wait for the next day." : "You allow {$limits['emails_week']} e-mails a week to the same people. More wait.").$quiet];
        }

        return null;
    }

    /** Whether the AI may decide this without a person: allowed, inside the limits and without any doubt. */
    public function alone(Approval $approval, ?ContentItem $item = null): bool
    {
        $ready = $approval->action_type !== 'publish_channel' || ! empty($approval->payload['account_id']);

        // An e-mail to a company that did not ask for it is always decided by a person.
        $ready = $ready && ! ($approval->action_type === 'send_outreach' && ! empty($approval->payload['mail']));

        return $ready && $approval->action_type !== 'start_ad' && $this->may(self::kind($approval)) === 'do' && ! $item?->warnings && ! $item?->openQuestions() && ($this->note($approval)['inside'] ?? true);
    }
}
