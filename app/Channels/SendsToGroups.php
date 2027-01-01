<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\Contact;

/** An e-mail service that can send to a part of an audience. It adds the unsubscribe link and leaves out who said no there. */
interface SendsToGroups
{
    /**
     * Adds up to 500 people who agreed. Nobody who unsubscribed there is signed up again.
     *
     * @param  list<Contact>  $people
     * @return array{added: int, refused: int}
     */
    public function addMembers(ChannelAccount $account, string $audience, array $people): array;

    /**
     * Makes a group inside the audience and returns its number, for the "segment" of a post.
     *
     * @param  list<Contact>  $people
     */
    public function group(ChannelAccount $account, string $audience, string $name, array $people): string;
}
