<?php

namespace App\Channels;

use App\Models\ChannelAccount;

/** A channel that says how published posts did, but has no comments or messages to answer from here. */
interface ShowsResults
{
    /**
     * Posts the channel does not know, or cannot count, are left out.
     *
     * @param  list<array{url: string, target: string}>  $posts  At most 50, all from one account
     * @return array<string, array{likes: int, comments: int, shares: int, reach: ?int}> By address. "reach" is how often it was seen
     */
    public function figures(ChannelAccount $account, array $posts): array;
}
