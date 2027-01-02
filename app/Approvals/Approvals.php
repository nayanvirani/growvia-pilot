<?php

namespace App\Approvals;

use App\Ai\Prompts;
use App\Catalog\MarketTexts;
use App\Catalog\Prices;
use App\Channels\Channels;
use App\Channels\Social;
use App\Contacts\Returning;
use App\Growth\AdChanges;
use App\Growth\AdStart;
use App\Guard\Rules;
use App\Jobs\ExecuteApproval;
use App\Leads\Crm;
use App\Leads\Mailbox;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Suppression;
use App\Models\Task;
use App\Pictures\Pictures;
use App\Platform\Features;
use App\Platform\Providers;
use App\Stores\ConnectorException;
use App\Stores\Markets;
use App\Stores\Stores;
use App\Studio\Videos;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The only path to an outside or sensitive action. The payload is frozen when approval is requested, so what
 * runs is exactly what the reviewer saw. When the matching account is not connected yet, an approved item
 * waits and goes out once the owner has connected it and chosen the place.
 */
class Approvals
{
    public function __construct(private Stores $stores, private Channels $channels, private TenantContext $context, private Rules $rules) {}

    public function request(ContentItem $item, ?int $userId = null, ?string $reason = null): Approval
    {
        if ($open = Approval::where('content_item_id', $item->id)->where('status', 'pending')->first()) {
            return $open;
        }
        $item->loadMissing('product.store', 'lead');
        // An automatic e-mail is only approved here. It goes out by its own rule, to one customer after the other.
        $manual = ($item->destination['manual'] ?? false) || isset($item->meta['auto']);
        [$action, $title, $needs, $payload] = match (true) {
            $item->type === 'outreach' => ['send_outreach', 'Message to '.($item->lead->company ?? 'a buyer').": {$item->title}", null,
                ['lead_id' => $item->lead_id, 'subject' => $item->title, 'body' => $item->body, 'mail' => $item->lead ? app(Mailbox::class)->plan($item->lead, (string) $item->body) : null]],
            $item->type === 'listing' && $item->product && (Markets::takes($item->product->store, 'texts') || $item->product->store->platform === 'web') => ['publish_product', "Change the store listing: {$item->product->title}", 'store', [
                'product_id' => $item->product_id, 'before' => $item->product->only(['title', 'description', 'meta_title', 'meta_description']),
                'changes' => ['title' => $item->title, 'description' => self::withFaqs($item), 'meta_title' => $item->meta['meta_title'] ?? null, 'meta_description' => $item->meta['meta_description'] ?? null],
            ]],
            $item->type === 'market_listing' && ($there = MarketTexts::live($item)) !== null => ['publish_product', 'Change the listing on '.Markets::name($item->channel).": {$there->title}", 'store', MarketTexts::change($item, $there)],
            Channels::goesOut($item) && ! $manual => $this->channelRequest($item),
            default => ['approve_content', "Text: {$item->title}", null, ['type' => $item->type, 'title' => $item->title, 'body' => self::withFaqs($item)]],
        };
        $approval = new Approval(['content_item_id' => $item->id, 'requested_by' => $userId, 'action_type' => $action, 'title' => mb_substr($title, 0, 250), 'needs' => $needs, 'reason' => $reason, 'payload' => $payload + ['publish_at' => $item->scheduled_at?->toIso8601String()]]);
        $approval->risk = $action === 'approve_content' ? 1 : Rules::WORK[Rules::kind($approval)];
        $approval->save();
        $approval->refresh(); // Brings the defaults of the table, such as the status.
        $item->update(['status' => 'review']);
        Audit::log('approval.requested', $approval->title);

        return $approval;
    }

    /**
     * For work of the agent and of automations. The owner's rules decide: a person is asked, it is done at once,
     * or it stays a draft because the AI never does this here.
     */
    public function offer(ContentItem $item, ?string $reason = null, bool $ask = false): ?Approval
    {
        $item->loadMissing('product.store');
        $approval = DB::transaction(function () use ($item, $reason) {
            $approval = $this->request($item, null, $reason);
            if ($this->rules->may(Rules::kind($approval)) !== 'never') {
                return $approval;
            }
            $approval->delete();
            $item->update(['status' => 'draft']);

            return null;
        });
        if ($approval && ! $ask && $approval->status === 'pending' && $approval->action_type !== 'approve_content' && $this->rules->alone($approval, $item)) {
            $this->decide($approval, true, 'Done by your rules for the AI agent', byRule: true);
        }

        return $approval;
    }

    /** Only some shops let an app change a price. Of a product with variants, one variant is changed at a time. */
    public function price(Product $product, float $new, ?int $userId = null, ?string $reason = null, bool $back = false, ?string $variant = null): Approval
    {
        $product->loadMissing('store');
        if (! Features::on('prices', $this->context->tenant())) {
            throw new UserError('Changing prices from here is not part of your plan right now.');
        }
        if (! Markets::takes($product->store, 'prices') || $product->store->status === 'disconnected') {
            throw new UserError('The price of this product cannot be changed from here. Change it in your shop.');
        }
        $one = null;
        if ($product->variants > 1 || $product->options) {
            if (! self::variantPrices($product)) {
                throw new UserError('This product has variants with their own prices. Change them in your shop.');
            }
            if ($variant === null) {
                throw new UserError('This product has variants with their own prices. Change them one by one on the page of the product.');
            }
            $one = collect($product->options)->firstWhere('id', $variant) ?? throw new UserError('This variant is no longer in your shop.');
            $product = (clone $product)->fill(['price' => $one['price'] ?? 0]); // Only to count with. It is never saved.
        } elseif ($variant !== null) {
            throw new UserError('This product has no variants.');
        }
        $new = round($new, 2);
        if ($new <= 0 || (float) $product->price <= 0 || $new === round((float) $product->price, 2)) {
            throw new UserError('Enter a new price that is different from the one now.');
        }
        $back || $this->rules->assertPrice($product, $new); // The price from before an offer was fine once.
        if (Approval::where('action_type', 'change_price')->whereIn('status', ['pending', 'approved', 'waiting', 'executing'])->where('payload->product_id', $product->id)->get(['id', 'payload'])->contains(fn ($a) => ($a->payload['variant'] ?? null) === $variant)) {
            throw new UserError('A new price for this '.($one ? 'variant' : 'product').' is already waiting. Decide that one first.');
        }
        $left = fn (float $price) => Prices::check($product->replicate()->fill(['price' => $price]), Prices::rules($this->context->tenant()))['margin'] ?? null;
        $approval = Approval::create(['requested_by' => $userId, 'action_type' => 'change_price', 'risk' => Rules::WORK['prices'], 'needs' => 'store', 'title' => mb_substr("Change the price: {$product->title}".($one ? ", {$one['title']}" : ''), 0, 250), 'reason' => $reason,
            'payload' => ['product_id' => $product->id, 'currency' => $product->currency, 'before' => (string) $product->price, 'after' => number_format($new, 2, '.', ''), 'margin_before' => $left((float) $product->price), 'margin_after' => $left($new)] + ($back ? ['back' => true] : []) + ($one ? ['variant' => $variant, 'variant_title' => $one['title']] : [])]);
        $approval->refresh();
        Audit::log('approval.requested', $approval->title);
        if ($userId === null && $this->rules->alone($approval)) {
            $this->decide($approval, true, 'Done by your rules for the AI agent', byRule: true);
        }

        return $approval;
    }

    /** Whether the single variants of this product can get a new price from here. */
    public static function variantPrices(Product $product): bool
    {
        return in_array($product->store->platform, ['shopify', 'woocommerce'], true) && ! empty($product->options[0]['id']);
    }

    /** Puts a decision off until tomorrow morning. */
    public function later(Approval $approval): void
    {
        $until = now($this->context->tenant()->timezone)->addDay()->setTime(8, 0)->utc();
        if (! Approval::whereKey($approval->id)->where('status', 'pending')->update(['later_until' => $until])) {
            throw new UserError('This was already decided.');
        }
    }

    /** What goes on the product page: the description and, unless switched off, the questions below it. */
    /** Planned posts about a product go back to drafts. A person always decides about this. Null when none is planned. */
    public function pausePosts(Product $product, string $reason): ?Approval
    {
        $posts = self::planned($product->id)->orderBy('scheduled_at')->get(['title', 'scheduled_at']);
        $open = Approval::where('action_type', 'pause_posts')->where('status', 'pending')->where('payload->product_id', $product->id)->first();
        if ($posts->isEmpty() || $open) {
            return $open;
        }
        $n = count($posts);
        $tz = $this->context->tenant()->timezone;
        $approval = Approval::create(['action_type' => 'pause_posts', 'risk' => 2, 'title' => mb_substr("Pause {$n} planned ".($n === 1 ? 'post' : 'posts')." about {$product->title}", 0, 250), 'reason' => $reason, 'payload' => ['product_id' => $product->id, 'body' => $posts->map(fn ($p) => $p->scheduled_at?->setTimezone($tz)->format('j M, H:i').": {$p->title}")->implode("\n")]]);
        Audit::log('approval.requested', $approval->title);

        return $approval->refresh();
    }

    private static function planned(int $product): Builder
    {
        return ContentItem::where('product_id', $product)->where('status', 'scheduled');
    }

    public static function withFaqs(ContentItem $item): string
    {
        $faqs = in_array($item->type, ['listing', 'translated_listing', ...Prompts::PAGES], true) && empty($item->meta['faqs_off']) ? ($item->meta['faqs'] ?? []) : [];

        $scenes = array_map(fn ($s) => "{$s['seconds']} seconds: {$s['picture']}\n“{$s['words']}”", $item->meta['scenes'] ?? []);

        $points = $item->type === 'market_listing' ? implode("\n", array_map(fn ($b) => "- {$b}", $item->meta['bullets'] ?? []))."\n\n" : '';
        $words = ! empty($item->meta['search_words']) ? "\n\nHidden search words\n\n{$item->meta['search_words']}" : '';

        return trim($points.$item->body.$words.($scenes ? "\n\nScenes\n\n".implode("\n\n", $scenes) : '').($faqs ? "\n\nCommon questions\n\n".implode("\n\n", array_map(fn ($f) => "{$f['question']}\n{$f['answer']}", $faqs)) : ''));
    }

    private function channelRequest(ContentItem $item): array
    {
        $place = $item->destination ? $this->channels->destination($item, $item->destination) : $this->channels->defaultDestination($item);
        $provider = $place['provider'] ?? Channels::usual($item->type);
        $group = $item->type === 'email' ? $item->meta['group'] ?? null : null;
        $video = $item->type === 'video_script' ? $item->meta['video'] : null;
        if ($video && ! is_bool($video['kids'])) {
            throw new UserError('Say first whether the video is made for children. YouTube asks for this.');
        }
        $text = ['title' => $item->title, 'body' => trim($item->body."\n\n".implode(' ', $item->meta['hashtags'] ?? []))];

        return ['publish_channel', $group ? 'E-mail to the group “'.Returning::GROUPS[$group][0]."”: {$item->title}" : ($place ? "Publish to {$place['target_name']}" : 'Publish to '.Providers::name($provider)).": {$item->title}", $provider, ($place ?? ['provider' => $provider, 'link' => $item->meta['link'] ?? $item->product?->url, 'image_url' => $item->meta['image_url'] ?? $item->product?->images[0] ?? null]) + $text + ($group ? ['group' => $group, 'content_item_id' => $item->id] : []) + ($video ? ['video' => $video] : []) + ['ai_picture' => Pictures::isAi($place['image_url'] ?? $item->meta['image_url'] ?? null)]];
    }

    public function decide(Approval $approval, bool $approve, ?string $note = null, bool $byRule = false): Approval
    {
        if ($approve && $approval->contentItem?->openQuestions()) {
            throw new UserError('Confirm the marked facts first.');
        }
        $approve && ! $byRule && $this->assertMoney($approval->action_type, $approval->payload);
        $claimed = Approval::whereKey($approval->id)->where('status', 'pending')->update(['status' => $approve ? 'approved' : 'rejected', 'note' => $note, 'reviewed_by' => $byRule ? null : Audit::userId(), 'reviewed_at' => now()]);
        if (! $claimed) {
            throw new UserError('This was already decided.');
        }
        $approval->refresh();
        Audit::log($approve ? 'approval.approved' : 'approval.rejected', $approval->title);
        if ($approve) {
            ExecuteApproval::dispatch($approval->id, $approval->tenant_id)->afterCommit();
        } else {
            $approval->contentItem?->update(['status' => 'rejected']);
            Social::reopen($approval);
        }

        return $approval;
    }

    /** What an ad would cost at most, or how much more in 30 days. Null for work that spends nothing. */
    public static function cost(string $action, array $p): ?float
    {
        if ($action === 'start_ad') {
            return (float) $p['most'];
        }
        if ($action !== 'change_ad') {
            return null;
        }
        $day = fn (array $x) => ($x['on'] ?? true) ? (float) ($x['budget'] ?? 0) : 0.0;
        $more = 30 * ($day($p['after']) - $day($p['before']));
        $starts = ($p['after']['on'] ?? true) && ! ($p['before']['on'] ?? true);

        return $more > 0 || $starts ? round(max(0, $more), 2) : null;
    }

    /** An owner can say how much money one decision of a person may cost. */
    private function assertMoney(string $action, array $p): void
    {
        $this->assertCost(self::cost($action, $p), $p['currency'] ?? null);
    }

    private function assertCost(?float $cost, ?string $currency): void
    {
        $user = Audit::userId();
        $limit = $cost !== null && $user ? DB::table('tenant_user')->where('tenant_id', $this->context->id())->where('user_id', $user)->where('role', '!=', 'owner')->whereNotNull('spend_limit')->first(['spend_limit', 'spend_currency']) : null;
        if (! $limit) {
            return;
        }
        $most = "{$limit->spend_currency} ".number_format((float) $limit->spend_limit);
        if ($cost === 0.0 || $currency !== $limit->spend_currency) {
            throw new UserError("You may approve costs up to {$most}. What this would cost in {$limit->spend_currency} is not known, so an owner must decide.");
        }
        if ($cost > (float) $limit->spend_limit) {
            throw new UserError("This can cost {$currency} ".number_format($cost).". You may approve up to {$most}, so an owner must decide.");
        }
    }

    /**
     * One answer for changes that belong together. When one fails, the others still count and the person is told.
     *
     * @return array{done: int, left: list<string>}
     */
    public function together(string $bundle, bool $approve): array
    {
        $items = Approval::with('contentItem')->where('bundle', $bundle)->open()->orderBy('id')->get();
        if ($items->isEmpty()) {
            throw new UserError('This was already decided.');
        }
        $costs = $items->map(fn ($a) => self::cost($a->action_type, $a->payload))->filter(fn ($c) => $c !== null);
        if ($approve && $costs->isNotEmpty()) {
            $this->assertCost($costs->sum(), $items->contains(fn ($a) => self::cost($a->action_type, $a->payload) === 0.0) ? null : $items->first()->payload['currency'] ?? null); // The sum counts, not each part.
        }
        [$done, $left] = [0, []];
        foreach ($items as $a) {
            try {
                $this->decide($a, $approve);
                $done++;
            } catch (UserError $e) {
                $left[] = "{$a->title}: {$e->getMessage()}";
            }
        }

        return compact('done', 'left');
    }

    /** Decides what is open. Work with a high risk and unconfirmed facts are left for a person to read. */
    public function decideAll(bool $approve): array
    {
        $count = 0;
        $left = 0;
        Approval::with('contentItem')->open()->chunkById(100, function ($items) use ($approve, &$count, &$left) {
            foreach ($items as $approval) {
                if ($approve && ($approval->risk > 2 || $approval->contentItem?->openQuestions())) {
                    $left++;

                    continue;
                }
                $this->decide($approval, $approve);
                $count++;
            }
        });

        return ['done' => $count, 'left' => $left];
    }

    /** What nobody decided on for a long time is out of date: its price, text or moment no longer fits. The draft stays. */
    public function expire(): int
    {
        $days = (int) config('growvia.approval_days');
        if ($days < 1) {
            return 0;
        }
        $count = 0;
        Approval::with('contentItem')->open()->where('created_at', '<', now()->subDays($days))->chunkById(100, function ($items) use (&$count, $days) {
            foreach ($items as $a) {
                if (Approval::whereKey($a->id)->where('status', 'pending')->update(['status' => 'overdue', 'note' => "Nobody decided within {$days} days", 'reviewed_at' => now()])) {
                    $a->contentItem?->update(['status' => 'draft']);
                    Social::reopen($a);
                    $count++;
                }
            }
        });
        if ($count) {
            Audit::alert($count === 1 ? "A request waited {$days} days and was taken off the list. Its draft is still there." : "{$count} requests waited {$days} days and were taken off the list. Their drafts are still there.", 'info', '/approvals?show=history');
        }

        return $count;
    }

    /** The worker was stopped in the middle. Nobody can tell whether the change went out, so a person looks before it is tried again. */
    public function interrupted(int $id): void
    {
        $approval = Approval::whereIn('status', ['approved', 'executing'])->find($id);
        if (! $approval) {
            return;
        }
        if (isset($approval->payload['undoes'])) {
            Approval::whereKey($approval->payload['undoes'])->update(['undone_at' => null]);
        }
        $approval->update(['status' => 'failed', 'error' => $approval->status === 'approved' ? 'This was interrupted before it started. Try again.' : 'This was interrupted, so it may already have gone out. Look there first, and try again only if it did not.']);
        Social::reopen($approval);
        Audit::alert("This was interrupted: {$approval->title}", 'error', '/approvals?show=history');
    }

    public function retry(Approval $approval): void
    {
        if (isset($approval->payload['undoes'])) {
            throw new UserError('Press Undo on the original change to try again.');
        }
        if (! Approval::whereKey($approval->id)->where('status', 'failed')->update(['status' => 'approved', 'error' => null])) {
            throw new UserError('Only failed actions can be tried again.');
        }
        if ($approval->payload['conflict'] ?? false) {
            Audit::log('approval.replaced_newer', $approval->title);
            $approval->update(['payload' => ['conflict' => false] + $approval->payload]);
        }
        ExecuteApproval::dispatch($approval->id, $approval->tenant_id);
    }

    /** Puts the old text back into the shop. A reviewer decides this, so it needs no second approval. */
    public function undo(Approval $approval): Approval
    {
        if (! $approval->can_undo) {
            throw new UserError('This cannot be undone.');
        }
        if ($approval->action_type === 'change_ad') {
            return $this->undoAd($approval);
        }
        $id = $approval->payload['product_id'];
        $price = $approval->action_type === 'change_price';
        $newer = Approval::where('action_type', $approval->action_type)->where('status', 'executed')->whereNull('undone_at')->where('payload->product_id', $id)
            ->where(fn ($q) => $q->where('executed_at', '>', $approval->executed_at)->orWhere(fn ($w) => $w->where('executed_at', $approval->executed_at)->where('id', '>', $approval->id)))->get(['id', 'payload'])->contains(fn ($a) => ($a->payload['variant'] ?? null) === ($approval->payload['variant'] ?? null));
        if ($newer) {
            throw new UserError(($price ? 'This price' : 'This listing').' was changed again later. Undo the newest change first.');
        }

        return DB::transaction(function () use ($approval, $id, $price) {
            if (! Approval::whereKey($approval->id)->whereNull('undone_at')->update(['undone_at' => now()])) {
                throw new UserError('This is already being undone.');
            }
            $undo = Approval::create([
                'action_type' => $price ? 'change_price' : 'restore_product', 'risk' => 3, 'title' => mb_substr(($price ? 'Put back the old price: ' : 'Put back the old text: ').(Product::find($id)?->title ?? $approval->title).(isset($approval->payload['variant_title']) ? ", {$approval->payload['variant_title']}" : ''), 0, 250), 'requested_by' => Audit::userId(), 'reviewed_by' => Audit::userId(), 'reviewed_at' => now(), 'status' => 'approved',
                'payload' => $price ? ['undoes' => $approval->id, 'before' => $approval->payload['after'], 'after' => $approval->payload['before'], 'margin_before' => $approval->payload['margin_after'], 'margin_after' => $approval->payload['margin_before']] + $approval->payload : ['product_id' => $id, 'undoes' => $approval->id, 'before' => $approval->payload['changes'], 'changes' => array_map(Stores::plain(...), $approval->original)],
            ]);
            Audit::log('approval.undone', $approval->title);
            ExecuteApproval::dispatch($undo->id, $undo->tenant_id)->afterCommit();

            return $undo;
        });
    }

    /** The campaign gets back what it had. If somebody changed it since then, nothing is touched. */
    private function undoAd(Approval $approval): Approval
    {
        $p = $approval->payload;
        $this->assertMoney('change_ad', ['before' => $p['after'], 'after' => $p['before']] + $p);

        return DB::transaction(function () use ($approval, $p) {
            if (! Approval::whereKey($approval->id)->whereNull('undone_at')->update(['undone_at' => now()])) {
                throw new UserError('This is already being undone.');
            }
            $undo = Approval::create(['action_type' => 'change_ad', 'risk' => Rules::WORK['ads'], 'title' => mb_substr("Undo the change of the ad campaign: {$p['name']}", 0, 250), 'requested_by' => Audit::userId(), 'reviewed_by' => Audit::userId(), 'reviewed_at' => now(), 'status' => 'approved',
                'payload' => ['undoes' => $approval->id, 'before' => $p['after'], 'after' => $p['before']] + $p]);
            Audit::log('approval.undone', $approval->title);
            ExecuteApproval::dispatch($undo->id, $undo->tenant_id)->afterCommit();

            return $undo;
        });
    }

    /** Moves a planned text to another time. Text and place stay as approved, so nobody has to approve it again. */
    public function move(ContentItem $item, CarbonImmutable $at): void
    {
        if ($at->isPast()) {
            throw new UserError('Choose a time in the future.');
        }
        if (in_array($item->status, ['published', 'rejected'], true) || in_array($item->type, ['listing', 'outreach'], true)) {
            throw new UserError('This text cannot be moved.');
        }
        if (in_array($item->status, ['approved', 'scheduled'], true) && ! $this->context->can('approvals.review')) {
            throw new UserError('This is already approved. Ask an owner or admin to move it.');
        }
        DB::transaction(function () use ($item, $at) {
            $open = Approval::where('content_item_id', $item->id)->whereIn('status', ['pending', 'waiting', 'approved', 'executing', 'failed'])->lockForUpdate()->get();
            if ($open->contains('status', 'executing')) {
                throw new UserError('This is going out right now, so it cannot be moved.');
            }
            foreach ($open as $approval) {
                $missed = $approval->status === 'failed' && ($approval->payload['missed'] ?? false);
                $approval->update(['payload' => ['publish_at' => $at->utc()->toIso8601String(), 'missed' => false, 'moved' => null] + $approval->payload] + ($missed ? ['status' => 'approved', 'error' => null] : []));
                if ($missed) {
                    ExecuteApproval::dispatch($approval->id, $approval->tenant_id)->afterCommit();
                }
            }
            // An approved text without a date only needed one to be on the plan. One that waits for an account goes on waiting.
            $item->update(['scheduled_at' => $at, 'due_notified_at' => null] + ($item->status === 'approved' && $open->isEmpty() ? ['status' => 'scheduled'] : []));
            Audit::log('content.moved', $item->title);
        });
    }

    /** Stops everything still open for a draft that is being edited, deleted or posted by hand. */
    public function withdraw(ContentItem $item): void
    {
        Approval::where('content_item_id', $item->id)->whereIn('status', ['pending', 'waiting', 'approved', 'failed'])->update(['status' => 'cancelled']);
    }

    /** An account was connected or a place was chosen: approved items that waited for it can go out. */
    public function release(string $need): int
    {
        $tz = $this->context->tenant()->timezone;
        $day = CarbonImmutable::now($tz)->addDay()->setTime(10, 0);
        $released = 0;
        // An e-mail may use either account. A post approved for Facebook never appears somewhere else.
        $peers = in_array($need, Channels::EMAIL, true) ? Channels::EMAIL : [$need];
        foreach (Approval::with('contentItem.product.store')->where('status', 'waiting')->whereIn('needs', $peers)->orderBy('id')->get() as $approval) {
            $payload = $approval->payload;
            if ($need === 'store') {
                if (! Product::with('store')->find($payload['product_id'])?->store->live()) {
                    continue;
                }
            } else {
                try {
                    $place = match (true) {
                        ! empty($payload['account_id']) => $this->channels->again($payload),
                        $approval->contentItem !== null => $this->channels->defaultDestination($approval->contentItem),
                        default => null,
                    };
                } catch (UserError $e) {
                    $approval->update(['status' => 'failed', 'error' => $e->getMessage()]);

                    continue;
                }
                if (! $place || (isset($place['provider']) && ! in_array($place['provider'], $peers, true))) {
                    continue;
                }
                $payload = $place + $payload;
                // Planned times that passed while waiting are spread out, one a day.
                if (! empty($payload['publish_at']) && CarbonImmutable::parse($payload['publish_at'])->isPast()) {
                    $payload['publish_at'] = $day->utc()->toIso8601String();
                    $day = $day->addDay();
                }
            }
            $approval->update(['status' => 'approved', 'payload' => $payload, 'needs' => $payload['provider'] ?? $approval->needs]);
            ExecuteApproval::dispatch($approval->id, $approval->tenant_id)->afterCommit();
            $released++;
        }

        return $released;
    }

    public function execute(Approval $approval): void
    {
        $at = $approval->action_type === 'publish_channel' && ! empty($approval->payload['publish_at']) ? CarbonImmutable::parse($approval->payload['publish_at']) : null;
        if ($approval->status === 'approved') {
            if (! $at?->isFuture() && $this->rules->stopped()) {
                Approval::whereKey($approval->id)->where('status', 'approved')->update(['held_at' => now()]);

                return; // The scheduler brings it back after the next start.
            }
            if ($this->missing($approval)) {
                Approval::whereKey($approval->id)->where('status', 'approved')->update(['status' => 'waiting']);
                $approval->contentItem?->update(['status' => 'approved']);

                return;
            }
            if ($at?->isFuture()) {
                $approval->contentItem?->update(['status' => 'scheduled', 'scheduled_at' => $at]);

                return; // The scheduler comes back when it is time.
            }
        }
        // Claim first, so a duplicate job can never repeat an outside action.
        if (! $this->claim($approval, $at)) {
            return;
        }
        // The date may have been moved between reading and claiming.
        $approval->refresh();
        $at = $at && ! empty($approval->payload['publish_at']) ? CarbonImmutable::parse($approval->payload['publish_at']) : null;
        if ($at?->isFuture()) {
            $approval->update(['status' => 'approved']);

            return;
        }
        try {
            match ($approval->action_type) {
                'publish_product' => $this->publishProduct($approval),
                'restore_product' => $this->restoreProduct($approval),
                'change_price' => $this->changePrice($approval),
                'change_ad' => app(AdChanges::class)->apply($approval),
                'start_ad' => app(AdStart::class)->apply($approval),
                'update_crm' => app(Crm::class)->apply($approval),
                'answer_social' => app(Social::class)->apply($approval),
                'pause_posts' => self::planned($approval->payload['product_id'])->get()->each(function ($item) {
                    $this->withdraw($item);
                    $item->update(['status' => 'draft']);
                }),
                'send_outreach' => $this->prepareOutreach($approval),
                'publish_channel' => $this->publishChannel($approval, $at),
                'approve_content' => $approval->contentItem?->update(['status' => $approval->contentItem->scheduled_at?->isFuture() ? 'scheduled' : 'approved']),
            };
            Approval::whereKey($approval->id)->update(['status' => 'executed', 'executed_at' => now()]);
            Audit::log('approval.executed', $approval->title);
        } catch (\Throwable $e) {
            // The connection was refused before anything went out, so it can wait until the owner connects again.
            if ($e instanceof ConnectorException && $e->type === 'revoked' && ! isset($approval->payload['undoes']) && in_array($approval->action_type, ['publish_product', 'publish_channel', 'change_price'], true)) {
                Approval::whereKey($approval->id)->update(['status' => 'waiting']);
                $approval->contentItem?->update(['status' => 'approved']);

                return;
            }
            $known = $e instanceof UserError;
            if (isset($approval->payload['undoes'])) {
                Approval::whereKey($approval->payload['undoes'])->update(['undone_at' => null]);
            }
            Approval::whereKey($approval->id)->update(['status' => 'failed', 'error' => $known ? $e->getMessage() : 'Something went wrong on our side. Try again later.']);
            Social::reopen($approval);
            Audit::alert("This did not work: {$approval->title}", 'error', '/approvals?show=history');
            if (! $known) {
                report($e);
            }
        }
    }

    /** Posts and e-mails are claimed one after the other, so two at the same moment cannot pass a limit together. */
    private function claim(Approval $approval, ?CarbonImmutable $at): bool
    {
        $take = fn () => (bool) Approval::whereKey($approval->id)->where('status', 'approved')->update(['status' => 'executing', 'held_at' => null]);
        if ($approval->action_type !== 'publish_channel') {
            return $take();
        }

        return Cache::lock("publish:{$approval->tenant_id}", 20)->block(15, function () use ($approval, $at, $take) {
            $slot = $this->rules->slot($approval);
            // A post whose day passed long ago is refused further on, not moved again.
            if ($slot->isFuture() && ! $at?->lt(now()->subDay())) {
                $approval->update(['held_at' => null, 'payload' => ['publish_at' => $slot->utc()->toIso8601String(), 'moved' => 'Moved because of your limits or quiet hours.'] + $approval->payload]);
                $approval->contentItem?->update(['status' => 'scheduled', 'scheduled_at' => $slot->utc()]);

                return false;
            }

            return $take();
        });
    }

    private function missing(Approval $approval): bool
    {
        return match ($approval->action_type) {
            'publish_product', 'change_price' => ($store = Product::with('store')->find($approval->payload['product_id'])?->store) && ($store->platform === 'web' || $store->status === 'needs_reconnect'),
            'publish_channel' => empty($approval->payload['account_id']) || ChannelAccount::find($approval->payload['account_id'])?->status !== 'connected',
            default => false,
        };
    }

    private function publishChannel(Approval $approval, ?CarbonImmutable $at): void
    {
        if ($at?->lt(now()->subDay())) {
            throw new UserError('The planned time passed more than a day ago, so nothing was published. Choose a new time and send it again.');
        }
        $url = $this->channels->publish($approval->payload);
        $approval->contentItem?->update(['status' => 'published', 'published_at' => now(), 'external_url' => $url, 'destination' => $approval->payload]);
        if (isset($approval->payload['video']) && $approval->contentItem) {
            app(Videos::class)->forget($approval->contentItem); // It is online now.
        }
    }

    private function publishProduct(Approval $approval): void
    {
        $product = Product::with('store.integration')->find($approval->payload['product_id']) ?? throw new UserError('The product no longer exists.');
        // Read and saved first: once the shop is changed, its old text is gone.
        $now = $this->stores->original($product);
        if ($now && $this->differs($now, $approval) && $this->differs($this->stores->shown($product, $now), $approval)) {
            // Shown to the person, who can try again: then this is the text they agreed to replace.
            $seen = array_map(Stores::plain(...), $now);
            $approval->update(['payload' => ['before' => $seen + $approval->payload['before'], 'conflict' => true] + $approval->payload]);
            throw new UserError('The text in your store is not the one this was written for. Somebody may have changed it, so nothing was replaced. Compare both texts and decide.');
        }
        // An earlier try may have reached the shop although it reported an error. Then the text saved before it is the real one.
        if (! $approval->original || ! $now || ! $this->shows($now, $approval)) {
            $approval->update(['original' => $now]);
        }
        $this->stores->publish($product, $approval->payload['changes']);
        $approval->contentItem?->update(['status' => 'published', 'published_at' => now()]);
    }

    private function changePrice(Approval $approval): void
    {
        $product = Product::with('store.integration')->find($approval->payload['product_id']) ?? throw new UserError('The product no longer exists.');
        [$before, $after] = [(float) $approval->payload['before'], (float) $approval->payload['after']];
        $variant = $approval->payload['variant'] ?? null;
        $now = $this->stores->price($product, $variant);
        if (abs($now - $after) >= 0.005) { // Equal means that an earlier try got through.
            if (abs($now - $before) >= 0.005) {
                throw new UserError('The price in your store is not the one this was made for. Somebody may have changed it, so nothing was changed.');
            }
            // The owner may have set stricter limits since this was asked. Putting an old price back is always allowed.
            if (! isset($approval->payload['undoes']) && empty($approval->payload['back'])) {
                $this->rules->assertPrice((clone $product)->fill(['price' => $now]), $after);
            }
            $this->stores->setPrice($product, $after, $variant);
        }
        $approval->update(['original' => isset($approval->payload['undoes']) ? null : ['price' => $approval->payload['before']]]);
        if ($variant === null) {
            $product->update(['price' => $after]);

            return;
        }
        $options = array_map(fn ($o) => ($o['id'] ?? null) === $variant ? ['price' => number_format($after, 2, '.', '')] + $o : $o, $product->options ?? []);
        // Shopify shows the price of the first variant, WooCommerce the lowest one.
        $prices = array_filter(array_column($options, 'price'), is_numeric(...));
        $product->update(['options' => $options, 'price' => $prices ? ($product->store->platform === 'shopify' ? $options[0]['price'] : min($prices)) : $product->price]);
    }

    private function restoreProduct(Approval $approval): void
    {
        $source = Approval::findOrFail($approval->payload['undoes']);
        $product = Product::with('store.integration')->find($approval->payload['product_id']) ?? throw new UserError('The product no longer exists.');
        $now = $this->stores->original($product);
        // Equal to the original means that an earlier try got through; writing it again does no harm.
        if ($now != $source->original && ! $this->shows($now, $source)) {
            throw new UserError('This listing was changed in your store afterwards. Nothing was undone, so that newer text is not lost.');
        }
        $this->stores->restore($product, $source->original);
        $source->update(['undone_at' => now()]);
        if ($source->contentItem?->status === 'published') {
            $source->contentItem->update(['status' => 'draft', 'published_at' => null]);
        }
    }

    /** Whether the shop has words that nobody saw when this change was requested. An empty text cannot be lost. */
    private function differs(array $now, Approval $approval): bool
    {
        $words = fn (?string $text) => preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', Stores::plain((string) $text));
        foreach (['title', 'description', 'meta_title', 'meta_description'] as $field) {
            $ours = $approval->payload['changes'][$field] ?? '';
            $theirs = $ours === '' ? '' : $words($now[$field] ?? '');
            // An empty change is never sent. The words of this change itself mean that an earlier try got through.
            if (! array_key_exists($field, $approval->payload['before'] ?? []) || in_array($theirs, ['', $words($approval->payload['before'][$field]), $words(nl2br(e($ours)))], true)) {
                continue;
            }
            if ($field === 'title' && mb_strlen((string) $approval->payload['before'][$field]) >= 250 && str_starts_with($theirs, $words($approval->payload['before'][$field]))) {
                continue; // Our copy of a very long title is shorter.
            }

            return true;
        }

        return false;
    }

    /** Whether the shop shows the words this approval published. Shops change the formatting, so only words count. */
    private function shows(array $now, Approval $approval): bool
    {
        $words = fn (string $text) => preg_replace('/\s+/u', ' ', Stores::plain($text));
        foreach (['title', 'description'] as $field) {
            $ours = $approval->payload['changes'][$field] ?? '';
            // An empty text is never sent, so the shop keeps its own.
            if ($words($now[$field]) !== $words($ours === '' ? $approval->original[$field] : nl2br(e($ours)))) {
                return false;
            }
        }

        return true;
    }

    /** Goes out from the own mailbox when the reviewer saw that it would. Otherwise it becomes a task for a person. */
    private function prepareOutreach(Approval $approval): void
    {
        $lead = Lead::find($approval->payload['lead_id']) ?? throw new UserError('The company was removed.');
        if ($lead->status === 'suppressed' || Suppression::where('dedupe_key', $lead->dedupe_key)->exists()) {
            throw new UserError('This company is on the do-not-contact list.');
        }
        $p = $approval->payload;
        if (! empty($p['mail']) && app(Mailbox::class)->lineUp($lead, $approval->contentItem, $p['subject'], $p['mail'])) {
            $approval->contentItem?->update(['status' => 'approved']);

            return;
        }
        DB::transaction(function () use ($approval, $lead) {
            Task::create(['type' => 'outreach', 'lead_id' => $lead->id, 'title' => mb_substr("Send your message to {$lead->company}", 0, 250), 'link' => "/leads/{$lead->id}", 'due_on' => now()->addDays(2), 'details' => ($lead->contact_channel ? "Contact: {$lead->contact_channel}\n\n" : '')."{$approval->payload['subject']}\n\n{$approval->payload['body']}"]);
            $approval->contentItem?->update(['status' => 'approved']);
        });
    }
}
