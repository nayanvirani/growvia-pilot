<?php

namespace App\Channels;

use App\Models\ChannelAccount;

/** A channel where people react to posts and write to the shop. */
interface Talks
{
    /** @return list<array{ref: string, url: ?string, target: string, text: string, likes: int, comments: int, shares: int, at: string}> Newest posts of a place */
    public function posts(ChannelAccount $account, string $target): array;

    /** How many people saw a post, or null when the channel does not say. */
    public function reach(ChannelAccount $account, string $target, string $ref): ?int;

    /** @return list<array{external_id: string, person: ?string, text: string, at: string, url: ?string, answered: bool}> */
    public function comments(ChannelAccount $account, string $target, string $ref): array;

    /** The same for conversations. Only what people wrote since the last answer of the shop. */
    public function conversations(ChannelAccount $account, string $target): array;

    /** @param string $to Number of the comment, or of the person for a message */
    public function reply(ChannelAccount $account, string $target, string $kind, string $to, string $text): void;
}
