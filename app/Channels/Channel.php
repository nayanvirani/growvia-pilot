<?php

namespace App\Channels;

use App\Models\ChannelAccount;

interface Channel
{
    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string;

    /** @return array{external_id: string, name: string, credentials: array, expires_at: mixed} */
    public function connect(string $code, string $redirect, string $verifier = ''): array;

    /**
     * What the account offers, by kind.
     *
     * @return array<string, list<array{id: string, name: string}>>
     */
    public function options(ChannelAccount $account): array;

    /**
     * @param  array{target: string, target_name: string, title: string, body: string, link: ?string, image_url: ?string}  $post
     * @return string|null Public address of what was published
     */
    public function publish(ChannelAccount $account, array $post): ?string;

    /** @return list<array{source: string, campaign_name: string, figures: array}> Last 30 days */
    public function metrics(ChannelAccount $account): array;
}
