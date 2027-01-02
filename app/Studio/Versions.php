<?php

namespace App\Studio;

use App\Catalog\Facts;
use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Support\Audit;

/** Keeps the earlier wording of a text, so a change or a rewrite can be taken back. */
class Versions
{
    private const MOST = 20;

    /** What counts as wording. Dates, places and pictures are not part of it. */
    private const META = ['meta_title', 'meta_description', 'hashtags', 'faqs', 'faqs_off', 'scenes', 'sources', 'bullets', 'search_words'];

    /** @return array{title: string, body: ?string, meta: array, questions: ?array} */
    public static function wording(ContentItem $item): array
    {
        return ['title' => $item->title, 'body' => $item->body, 'meta' => array_filter(array_intersect_key($item->meta ?? [], array_flip(self::META))), 'questions' => $item->questions];
    }

    /** Stores the wording from before a change, if the change touched it. */
    public static function keep(ContentItem $item, array $before, string $reason): void
    {
        $now = self::wording($item);
        // Databases may reorder JSON keys, so the parts are compared by value.
        if ($before['title'] === $now['title'] && (string) $before['body'] === (string) $now['body'] && $before['meta'] == $now['meta']) {
            return;
        }
        ContentVersion::create($before + ['content_item_id' => $item->id, 'user_id' => Audit::userId(), 'reason' => $reason]);
        $old = ContentVersion::where('content_item_id', $item->id)->latest('id')->skip(self::MOST)->take(100)->pluck('id');
        if ($old->isNotEmpty()) {
            ContentVersion::whereIn('id', $old)->delete();
        }
    }

    /** Puts an earlier wording back as a draft. The current one is kept as a version too. */
    public static function restore(ContentItem $item, ContentVersion $version): void
    {
        $before = self::wording($item);
        $product = $item->product;
        $in = fn (string $text, ?array $list) => Facts::without([$text], $list) === [];
        // "No" meant the statement was corrected afterwards, so it is open again in the older wording.
        $questions = array_map(fn ($q) => ['answer' => match (true) {
            in_array($q['kind'] ?? null, ['picture', 'film'], true) => $q['answer'], $in($q['text'], $product?->facts) => 'yes',
            $q['answer'] === 'no' || $in($q['text'], $product?->not_true) => null, default => $q['answer'],
        }] + $q, $version->questions ?? []);
        $item->update([
            'title' => $version->title, 'body' => $version->body, 'questions' => $questions ?: null, 'status' => 'draft', 'due_notified_at' => null,
            'meta' => ($version->meta ?? []) + array_diff_key($item->meta ?? [], array_flip(self::META)),
        ]);
        self::keep($item, $before, 'restore');
    }

    public static function of(ContentItem $item): array
    {
        return ContentVersion::with('user:id,name')->where('content_item_id', $item->id)->latest('id')->get()
            ->map(fn ($v) => $v->only(['id', 'reason', 'title', 'body', 'meta', 'created_at']) + ['by' => $v->user?->name])->all();
    }
}
