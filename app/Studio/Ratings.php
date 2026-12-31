<?php

namespace App\Studio;

use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\TextRating;
use App\Models\User;

/** What people think of the texts the AI wrote. The next texts avoid what they did not like. */
class Ratings
{
    /** Kept the same as REASONS in resources/js/tenant/types.ts. */
    public const REASONS = [
        'fact' => 'It said something that is not true', 'long' => 'It was too long', 'short' => 'It was too short', 'tone' => 'It did not sound like us', 'general' => 'It was too general',
    ];

    /** More would push the product itself out of focus. */
    private const MOST = 8;

    /** One rating per person and wording: after a rewrite there is a new text to judge. */
    public static function rate(ContentItem $item, User $user, bool $good, array $reasons = [], ?string $note = null): void
    {
        $rating = self::mine($item, $user) ?? new TextRating(['content_item_id' => $item->id, 'user_id' => $user->id, 'type' => $item->type]);
        $rating->fill(['good' => $good, 'reasons' => $good ? null : (array_values($reasons) ?: null), 'note' => $good ? null : $note, 'learn' => true])->save();
    }

    public static function mine(ContentItem $item, User $user): ?TextRating
    {
        $written = ContentVersion::where('content_item_id', $item->id)->where('reason', 'rewrite')->max('created_at');

        return TextRating::where('content_item_id', $item->id)->where('user_id', $user->id)->when($written, fn ($q) => $q->where('created_at', '>=', $written))->latest('id')->first();
    }

    /** @return list<array{id: int, text: string, created_at: mixed}> The newest remarks that say what to do better. */
    public static function remarks(): array
    {
        return TextRating::where('good', false)->where('learn', true)->where(fn ($q) => $q->whereNotNull('note')->orWhereNotNull('reasons'))->latest('id')->limit(40)->get()
            ->map(fn ($r) => ['id' => $r->id, 'text' => implode('. ', array_filter([...array_values(array_intersect_key(self::REASONS, array_flip($r->reasons ?? []))), mb_substr((string) $r->note, 0, 300)])), 'created_at' => $r->created_at])
            ->filter(fn ($r) => $r['text'] !== '')->unique(fn ($r) => mb_strtolower($r['text']))->take(self::MOST)->values()->all();
    }

    /** The same remark can stand on several texts, so all of them stop counting. */
    public static function forget(TextRating $rating): void
    {
        TextRating::where('good', false)->where('learn', true)->get()
            ->filter(fn ($r) => $r->reasons == $rating->reasons && mb_strtolower((string) $r->note) === mb_strtolower((string) $rating->note))->each->update(['learn' => false]);
    }
}
