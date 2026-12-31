<?php

namespace App\Approvals;

use App\Channels\Channels;
use App\Jobs\ExecuteApproval;
use App\Models\Approval;
use App\Models\ContentItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Suppression;
use App\Models\Task;
use App\Pictures\Pictures;
use App\Platform\Providers;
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
        $faqs = $item->type === 'listing' && empty($item->meta['faqs_off']) ? ($item->meta['faqs'] ?? []) : [];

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

    public function retry(Approval $approval): void
    {
        if (! Approval::whereKey($approval->id)->where('status', 'failed')->update(['status' => 'approved', 'error' => null])) {
            throw new UserError('Only failed actions can be tried again.');
        }
        ExecuteApproval::dispatch($approval->id, $approval->tenant_id);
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
                    $place = $approval->contentItem ? $this->channels->defaultDestination($approval->contentItem) : null;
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
        try {
            match ($approval->action_type) {
                'publish_product' => $this->publishProduct($approval),
                'send_outreach' => $this->prepareOutreach($approval),
                'publish_channel' => $this->publishChannel($approval, $at),
                'approve_content' => $approval->contentItem?->update(['status' => $approval->contentItem->scheduled_at?->isFuture() ? 'scheduled' : 'approved']),
            };
            Approval::whereKey($approval->id)->update(['status' => 'executed', 'executed_at' => now()]);
            Audit::log('approval.executed', $approval->title);
        } catch (\Throwable $e) {
            $known = $e instanceof UserError;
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
            'publish_product' => Product::with('store')->find($approval->payload['product_id'])?->store->platform === 'web',
            'publish_channel' => empty($approval->payload['account_id']),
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
        $this->stores->publish($product, $approval->payload['changes']);
        $approval->contentItem?->update(['status' => 'published', 'published_at' => now()]);
    }

    /** Messages to companies are never sent by the platform: approval creates a task for a person. */
    private function prepareOutreach(Approval $approval): void
    {
        $lead = Lead::find($approval->payload['lead_id']) ?? throw new UserError('The company was removed.');
        if ($lead->status === 'suppressed' || Suppression::where('dedupe_key', $lead->dedupe_key)->exists()) {
            throw new UserError('This company is on the do-not-contact list.');
        }
        DB::transaction(function () use ($approval, $lead) {
            Task::create(['type' => 'outreach', 'title' => mb_substr("Send your message to {$lead->company}", 0, 250), 'link' => "/leads/{$lead->id}", 'due_on' => now()->addDays(2), 'details' => ($lead->contact_channel ? "Contact: {$lead->contact_channel}\n\n" : '')."{$approval->payload['subject']}\n\n{$approval->payload['body']}"]);
            $approval->contentItem?->update(['status' => 'approved']);
        });
    }
}
