<?php

namespace App\Channels;

use App\Models\ChannelAccount;

/** An ad account whose campaigns may be switched on and off, and whose daily budget may be changed. Nothing else. */
interface ChangesAds
{
    /** What the person allowed at the provider when connecting. */
    public function mayChangeAds(ChannelAccount $account): bool;

    /** @return array{on: bool, budget: ?float} The budget is null when it is not set for this campaign alone. */
    public function readAd(ChannelAccount $account, string $campaign): array;

    /** @param array{on?: bool, budget?: float} $change */
    public function changeAd(ChannelAccount $account, string $campaign, array $change): void;
}
