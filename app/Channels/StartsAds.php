<?php

namespace App\Channels;

use App\Models\ChannelAccount;

/** An ad account in which a whole new campaign can be made, after a person approved every part of it. */
interface StartsAds extends ChangesAds
{
    public function adCurrency(ChannelAccount $account): ?string;

    /**
     * Makes the campaign and starts it. A second call with the same key must not make a second one.
     *
     * @param  array<string, mixed>  $ad  The approved campaign, see AdStart::request()
     * @return string Number of the campaign
     */
    public function startAd(ChannelAccount $account, array $ad, string $key): string;

    /** Where the ads were shown, and what the keywords bid. @return array{places: list<array>, bids?: list<array>} */
    public function advice(ChannelAccount $account): array;
}
