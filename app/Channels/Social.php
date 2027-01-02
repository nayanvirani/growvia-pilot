<?php

namespace App\Channels;

use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Approvals\Approvals;
use App\Growth\Reviews;
use App\Guard\Rules;
use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\ContentItem;
use App\Models\SocialMessage;
use App\Platform\Features;
use App\Platform\Providers;
use App\Stores\ConnectorException;
use App\Support\Audit;
use App\Support\UserError;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** What happens after a post: likes and reach, comments and messages, and the answers to them. */
class Social
{
    /** Facebook and Instagram let a shop write only within a day after the person wrote. */
    public const HOURS = 24;

    /** Comments and messages are deleted here after this many days. */
    public const KEEP = 90;

    private const DAYS = 30;

    public function __construct(private TenantContext $context, private AiRouter $ai, private Prompts $prompts) {}

    /** Reads every place of an account. One that refuses does not stop the others. */
    public function read(ChannelAccount $account, Talks $channel): void
    {
        if (! Features::on('social', $this->context->tenant())) {
            return;
        }
        $new = 0;
        foreach (array_slice($account->options['publish'] ?? [], 0, 10) as $place) {
            try {
                $posts = $channel->posts($account, $place['id']);
                $items = $this->results($account, $channel, $place['id'], $posts);
                if (config('growvia.meta.inbox')) {
                    $new += $this->comments($account, $channel, $place, $posts, $items) + $this->conversations($account, $channel, $place);
                }
            } catch (ConnectorException $e) {
                if ($e->type === 'revoked') {
                    throw $e;
                }
                report($e); // For example a right that was not given. Posting and ads go on.
            }
        }
        if ($new) {
            Audit::alert($new === 1 ? 'Somebody wrote to you on Facebook or Instagram.' : "{$new} new comments and messages on Facebook or Instagram.", 'info', '/campaigns/inbox');
        }
    }

    /** For channels that only tell figures. Old posts hardly change, so they keep what they have. */
    public function figures(ChannelAccount $account, ShowsResults $channel): void
    {
        if (! Features::on('social', $this->context->tenant())) {
            return;
        }
        $items = ContentItem::where('status', 'published')->whereNotNull('external_url')->where('published_at', '>=', now()->subDays(self::DAYS))->latest('published_at')->limit(300)->get()
            ->filter(fn ($i) => (int) ($i->destination['account_id'] ?? 0) === $account->id)->take(50);
        $found = $items->isEmpty() ? [] : $channel->figures($account, $items->map(fn ($i) => ['url' => $i->external_url, 'target' => (string) ($i->destination['target'] ?? '')])->values()->all());
        foreach ($items as $item) {
            if ($f = $found[$item->external_url] ?? null) {
                $item->timestamps = false; // Figures are no change of the text.
                $item->update(['results' => $f + ['at' => now()->toIso8601String()]]);
            }
        }
    }

    /** @return array<string, int> Address of a post => our text */
    private function results(ChannelAccount $account, Talks $channel, string $target, array $posts): array
    {
        $by = array_column(array_filter($posts, fn ($p) => $p['url'] !== null), null, 'url');
        $ids = [];
        foreach (ContentItem::whereIn('external_url', array_keys($by))->get() as $item) {
            $p = $by[$item->external_url];
            $ids[$item->external_url] = $item->id;
            $reach = $item->results['reach'] ?? null;
            if ($item->published_at?->gt(now()->subDays(self::DAYS))) {
                try {
                    $reach = $channel->reach($account, $target, $p['ref']) ?? $reach;
                } catch (ConnectorException) {
                    // Small pages and some kinds of posts have no such figure.
                }
            }
            $item->timestamps = false; // Figures are no change of the text.
            $item->update(['results' => ['likes' => $p['likes'], 'comments' => $p['comments'], 'shares' => $p['shares'], 'reach' => $reach, 'at' => now()->toIso8601String()]]);
        }

        return $ids;
    }

    private function comments(ChannelAccount $account, Talks $channel, array $place, array $posts, array $items): int
    {
        $new = 0;
        $busy = array_filter($posts, fn ($p) => $p['comments'] > 0 && CarbonImmutable::parse($p['at'])->gt(now()->subDays(self::DAYS)));
        foreach (array_slice($busy, 0, 15) as $p) {
            foreach ($channel->comments($account, $place['id'], $p['ref']) as $c) {
                $new += $this->keep($account, $place, 'comment', $c, ['post' => mb_substr($p['text'], 0, 200) ?: null, 'url' => $c['url'] ?? $p['url'], 'content_item_id' => $items[$p['url']] ?? null]);
            }
        }

        return $new;
    }

    private function conversations(ChannelAccount $account, Talks $channel, array $place): int
    {
        return array_sum(array_map(fn ($c) => $this->keep($account, $place, 'message', $c, ['url' => $c['url']]), $channel->conversations($account, $place['id'])));
    }

    private function keep(ChannelAccount $account, array $place, string $kind, array $c, array $more): int
    {
        $at = CarbonImmutable::parse($c['at']);
        $m = SocialMessage::where('channel_account_id', $account->id)->where('external_id', $c['external_id'])->first();
        if (! $m && ($c['answered'] || trim($c['text']) === '' || $at->lt(now()->subDays(self::DAYS)))) {
            return 0;
        }
        if ($m && $c['answered']) {
            // Somebody answered there. An answer that is waiting here is no longer needed.
            if (in_array($m->status, ['open', 'asked'], true)) {
                $this->withdraw($m);
                $m->update(['status' => 'answered', 'answered_at' => now()]);
            }

            return 0;
        }
        $again = $m && $kind === 'message' && $at->gt($m->received_at);
        if ($m && ! $again) {
            return 0;
        }
        $again && $this->withdraw($m); // The answer was written for an older question.
        SocialMessage::updateOrCreate(['channel_account_id' => $account->id, 'external_id' => $c['external_id']], $more + [
            'target' => $place['id'], 'network' => str_starts_with($place['id'], 'ig:') ? 'instagram' : 'facebook', 'kind' => $kind, 'person' => $c['person'], 'text' => mb_substr($c['text'], 0, 4000), 'received_at' => $at, 'status' => 'open', 'answer' => null, 'answered_at' => null,
        ]);

        return 1;
    }

    private function withdraw(SocialMessage $m): void
    {
        $this->waiting($m)->update(['status' => 'cancelled']);
    }

    private function waiting(SocialMessage $m)
    {
        return Approval::where('action_type', 'answer_social')->whereIn('status', ['pending', 'failed'])->where('payload->message_id', $m->id);
    }

    /** Until when the shop may write, or null for a comment. */
    public static function until(SocialMessage $m): ?CarbonImmutable
    {
        return $m->kind === 'message' ? CarbonImmutable::parse($m->received_at)->addHours(self::HOURS) : null;
    }

    public function draft(SocialMessage $m): SocialMessage
    {
        $product = $m->contentItem?->product;
        $d = $this->ai->run($this->prompts->socialAnswer(Reviews::clean($m->text), $m->kind, $m->post, $product?->title, $product->facts ?? []))->data;
        $m->update(['answer' => trim($d['body'])]);

        return $m;
    }

    /** Asks for the answer to go out. Who may approve, and reads the text while sending it, has approved it. */
    public function send(SocialMessage $m, string $text, int $userId): SocialMessage
    {
        $this->assertOpen($m);
        $this->withdraw($m);
        $place = array_find($m->account->options['publish'] ?? [], fn ($p) => $p['id'] === $m->target)['name'] ?? Providers::name($m->account->provider);
        $approval = Approval::create(['requested_by' => $userId, 'action_type' => 'answer_social', 'risk' => Rules::WORK['messages'], 'title' => ($m->kind === 'message' ? 'Answer a message to ' : 'Answer a comment on ').mb_substr($place, 0, 150),
            'payload' => ['message_id' => $m->id, 'kind' => $m->kind, 'target_name' => $place, 'body' => $text, 'received_at' => $m->received_at->toIso8601String()]]);
        $m->update(['answer' => $text, 'status' => 'asked']);
        Audit::log('approval.requested', $approval->title);
        if ($this->context->can('approvals.review')) {
            app(Approvals::class)->decide($approval->refresh(), true);
        }

        return $m->refresh();
    }

    /** The answer was rejected, got too old or did not go out: the person is still waiting. */
    public static function reopen(Approval $approval): void
    {
        if ($approval->action_type === 'answer_social') {
            SocialMessage::whereKey($approval->payload['message_id'])->where('status', 'asked')->update(['status' => 'open']);
        }
    }

    /** Runs after approval. */
    public function apply(Approval $approval): void
    {
        $m = SocialMessage::with('account')->find($approval->payload['message_id']) ?? throw new UserError('This comment or message no longer exists.');
        // A person may have written again since the answer was approved.
        if ($m->received_at->toIso8601String() !== $approval->payload['received_at']) {
            throw new UserError('The person wrote again in the meantime. Read it first and answer again.');
        }
        $this->assertOpen($m);
        $channel = app(Channels::class)->channel($m->account->provider);
        try {
            $channel->reply($m->account, $m->target, $m->kind, $m->kind === 'message' ? (string) $m->person : $m->external_id, $approval->payload['body']);
        } catch (ConnectorException $e) {
            throw $e->type === 'retryable' ? new UserError("{$e->getMessage()} The answer may be there anyway. Look before you try again.") : $e;
        }
        $m->update(['status' => 'answered', 'answered_at' => now()]);
    }

    private function assertOpen(SocialMessage $m): void
    {
        if (! config('growvia.meta.inbox') || $m->account?->status !== 'connected') {
            throw new UserError('The account is not connected, so the answer cannot be sent from here.');
        }
        if ($m->status === 'answered') {
            throw new UserError('This was already answered.');
        }
        if (self::until($m)?->isPast()) {
            throw new UserError('More than 24 hours have passed. Facebook and Instagram then only accept an answer in their own inbox.');
        }
    }
}
