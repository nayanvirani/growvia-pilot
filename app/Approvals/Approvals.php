<?php

namespace App\Approvals;

use App\Channels\Channels;
use App\Jobs\ExecuteApproval;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Suppression;
use App\Models\Task;
use App\Pictures\Pictures;
use App\Platform\Providers;
use App\Stores\ConnectorException;
use App\Stores\Stores;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only path to an outside or sensitive action. The payload is frozen when approval is requested, so what
 * runs is exactly what the reviewer saw. When the matching account is not connected yet, an approved item
 * waits and goes out once the owner has connected it and chosen the place.
 */
class Approvals
{
    public function __construct(private Stores $stores, private Channels $channels, private TenantContext $context) {}

    public function request(ContentItem $item, ?int $userId = null): Approval
    {
        if ($open = Approval::where('content_item_id', $item->id)->where('status', 'pending')->first()) {
            return $open;
        }
        $item->loadMissing('product.store', 'lead');
        $manual = $item->destination['manual'] ?? false;
        [$action, $title, $needs, $payload] = match (true) {
            $item->type === 'outreach' => ['send_outreach', 'Message to '.($item->lead->company ?? 'a buyer').": {$item->title}", null,
                ['lead_id' => $item->lead_id, 'subject' => $item->title, 'body' => $item->body]],
            $item->type === 'listing' && $item->product && $item->product->store->platform !== 'csv' => ['publish_product', "Change the store listing: {$item->product->title}", 'store', [
                'product_id' => $item->product_id, 'before' => $item->product->only(['title', 'description', 'meta_title', 'meta_description']),
                'changes' => ['title' => $item->title, 'description' => self::withFaqs($item), 'meta_title' => $item->meta['meta_title'] ?? null, 'meta_description' => $item->meta['meta_description'] ?? null],
            ]],
            isset(Channels::FOR_TYPE[$item->type]) && ! $manual => $this->channelRequest($item),
            default => ['approve_content', "Text: {$item->title}", null, ['type' => $item->type, 'title' => $item->title, 'body' => self::withFaqs($item)]],
        };
        $approval = Approval::create(['content_item_id' => $item->id, 'requested_by' => $userId, 'action_type' => $action, 'title' => mb_substr($title, 0, 250), 'needs' => $needs, 'payload' => $payload + ['publish_at' => $item->scheduled_at?->toIso8601String()]]);
        $item->update(['status' => 'review']);
        Audit::log('approval.requested', $approval->title);

        return $approval;
    }

    /** What goes on the product page: the description and, unless switched off, the questions below it. */
    public static function withFaqs(ContentItem $item): string
    {
        $faqs = in_array($item->type, ['listing', 'translated_listing'], true) && empty($item->meta['faqs_off']) ? ($item->meta['faqs'] ?? []) : [];

        return trim($item->body.($faqs ? "\n\nCommon questions\n\n".implode("\n\n", array_map(fn ($f) => "{$f['question']}\n{$f['answer']}", $faqs)) : ''));
    }

    private function channelRequest(ContentItem $item): array
    {
        $place = $item->destination ? $this->channels->destination($item, $item->destination) : $this->channels->defaultDestination($item);
        $provider = Channels::FOR_TYPE[$item->type];
        $text = ['title' => $item->title, 'body' => trim($item->body."\n\n".implode(' ', $item->meta['hashtags'] ?? []))];

        return ['publish_channel', ($place ? "Publish to {$place['target_name']}" : 'Publish to '.Providers::name($provider)).": {$item->title}", $provider, ($place ?? ['provider' => $provider, 'link' => $item->meta['link'] ?? $item->product?->url, 'image_url' => $item->meta['image_url'] ?? $item->product?->images[0] ?? null]) + $text + ['ai_picture' => Pictures::isAi($place['image_url'] ?? $item->meta['image_url'] ?? null)]];
    }

    public function decide(Approval $approval, bool $approve, ?string $note = null, bool $byRule = false): Approval
    {
        if ($approve && $approval->contentItem?->openQuestions()) {
            throw new UserError('Confirm the marked facts first.');
        }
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
        }

        return $approval;
    }

    /** Decides everything that is open. Items with unconfirmed facts are left for a person to read. */
    public function decideAll(bool $approve): array
    {
        $count = 0;
        $left = 0;
        Approval::with('contentItem')->where('status', 'pending')->chunkById(100, function ($items) use ($approve, &$count, &$left) {
            foreach ($items as $approval) {
                if ($approve && $approval->contentItem?->openQuestions()) {
                    $left++;

                    continue;
                }
                $this->decide($approval, $approve);
                $count++;
            }
        });

        return ['done' => $count, 'left' => $left];
    }

    /** The worker was stopped in the middle. Nobody can tell whether the change went out, so a person looks before it is tried again. */
    public function interrupted(int $id): void
    {
        $approval = Approval::whereIn('status', ['approved', 'executing'])->find($id);
        if (! $approval) {
            return;
        }
        if ($approval->action_type === 'restore_product') {
            Approval::whereKey($approval->payload['undoes'])->update(['undone_at' => null]);
        }
        $approval->update(['status' => 'failed', 'error' => $approval->status === 'approved' ? 'This was interrupted before it started. Try again.' : 'This was interrupted, so it may already have gone out. Look there first, and try again only if it did not.']);
        Audit::alert("This was interrupted: {$approval->title}", 'error', '/approvals?show=history');
    }

    public function retry(Approval $approval): void
    {
        if ($approval->action_type === 'restore_product') {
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
        $id = $approval->payload['product_id'];
        $newer = Approval::where('action_type', 'publish_product')->where('status', 'executed')->whereNull('undone_at')->where('payload->product_id', $id)
            ->where(fn ($q) => $q->where('executed_at', '>', $approval->executed_at)->orWhere(fn ($w) => $w->where('executed_at', $approval->executed_at)->where('id', '>', $approval->id)))->exists();
        if ($newer) {
            throw new UserError('This listing was changed again later. Undo the newest change first.');
        }

        return DB::transaction(function () use ($approval, $id) {
            if (! Approval::whereKey($approval->id)->whereNull('undone_at')->update(['undone_at' => now()])) {
                throw new UserError('This is already being undone.');
            }
            $undo = Approval::create([
                'action_type' => 'restore_product', 'title' => mb_substr('Put back the old text: '.(Product::find($id)?->title ?? $approval->title), 0, 250), 'requested_by' => Audit::userId(), 'reviewed_by' => Audit::userId(), 'reviewed_at' => now(), 'status' => 'approved',
                'payload' => ['product_id' => $id, 'undoes' => $approval->id, 'before' => $approval->payload['changes'], 'changes' => array_map(Stores::plain(...), $approval->original)],
            ]);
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
                $approval->update(['payload' => ['publish_at' => $at->utc()->toIso8601String()] + $approval->payload]);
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
        foreach (Approval::with('contentItem.product.store')->where('status', 'waiting')->where('needs', $need)->orderBy('id')->get() as $approval) {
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
                if (! $place) {
                    continue;
                }
                $payload = $place + $payload;
                // Planned times that passed while waiting are spread out, one a day.
                if (! empty($payload['publish_at']) && CarbonImmutable::parse($payload['publish_at'])->isPast()) {
                    $payload['publish_at'] = $day->utc()->toIso8601String();
                    $day = $day->addDay();
                }
            }
            $approval->update(['status' => 'approved', 'payload' => $payload]);
            ExecuteApproval::dispatch($approval->id, $approval->tenant_id)->afterCommit();
            $released++;
        }

        return $released;
    }

    public function execute(Approval $approval): void
    {
        $at = $approval->action_type === 'publish_channel' && ! empty($approval->payload['publish_at']) ? CarbonImmutable::parse($approval->payload['publish_at']) : null;
        if ($approval->status === 'approved') {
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
        if (! Approval::whereKey($approval->id)->where('status', 'approved')->update(['status' => 'executing'])) {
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
                'send_outreach' => $this->prepareOutreach($approval),
                'publish_channel' => $this->publishChannel($approval, $at),
                'approve_content' => $approval->contentItem?->update(['status' => $approval->contentItem->scheduled_at?->isFuture() ? 'scheduled' : 'approved']),
            };
            Approval::whereKey($approval->id)->update(['status' => 'executed', 'executed_at' => now()]);
            Audit::log('approval.executed', $approval->title);
        } catch (\Throwable $e) {
            // The connection was refused before anything went out, so it can wait until the owner connects again.
            if ($e instanceof ConnectorException && $e->type === 'revoked' && in_array($approval->action_type, ['publish_product', 'publish_channel'], true)) {
                Approval::whereKey($approval->id)->update(['status' => 'waiting']);
                $approval->contentItem?->update(['status' => 'approved']);

                return;
            }
            $known = $e instanceof UserError;
            if ($approval->action_type === 'restore_product') {
                Approval::whereKey($approval->payload['undoes'])->update(['undone_at' => null]);
            }
            Approval::whereKey($approval->id)->update(['status' => 'failed', 'error' => $known ? $e->getMessage() : 'Something went wrong on our side. Try again later.']);
            Audit::alert("This did not work: {$approval->title}", 'error', '/approvals?show=history');
            if (! $known) {
                report($e);
            }
        }
    }

    private function missing(Approval $approval): bool
    {
        return match ($approval->action_type) {
            'publish_product' => ($store = Product::with('store')->find($approval->payload['product_id'])?->store) && ($store->platform === 'web' || $store->status === 'needs_reconnect'),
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

    /** Messages to companies are never sent by the platform: approval creates a task for a person. */
    private function prepareOutreach(Approval $approval): void
    {
        $lead = Lead::find($approval->payload['lead_id']) ?? throw new UserError('The company was removed.');
        if ($lead->status === 'suppressed' || Suppression::where('dedupe_key', $lead->dedupe_key)->exists()) {
            throw new UserError('This company is on the do-not-contact list.');
        }
        DB::transaction(function () use ($approval, $lead) {
            Task::create(['type' => 'outreach', 'lead_id' => $lead->id, 'title' => mb_substr("Send your message to {$lead->company}", 0, 250), 'link' => "/leads/{$lead->id}", 'due_on' => now()->addDays(2), 'details' => ($lead->contact_channel ? "Contact: {$lead->contact_channel}\n\n" : '')."{$approval->payload['subject']}\n\n{$approval->payload['body']}"]);
            $approval->contentItem?->update(['status' => 'approved']);
        });
    }
}
