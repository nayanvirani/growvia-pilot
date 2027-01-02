<?php

namespace App\Platform;

use App\Channels\MetaChannel;

/** What a customer allowed at another website, in words, next to what the app needs there. */
class Permissions
{
    private const NEEDED = [
        'shopify' => ['read_products' => 'Read products', 'write_products' => 'Update a listing after you approve it', 'read_orders' => 'Read orders', 'read_customers' => 'Recognise returning customers'],
        'meta' => ['pages_show_list' => 'See your Pages', 'pages_manage_posts' => 'Publish an approved post', 'pages_read_engagement' => 'Read your Page', 'ads_read' => 'Read ad results', 'ads_management' => 'Change or start a campaign after you approve it',
            'instagram_basic' => 'See your Instagram account', 'instagram_content_publish' => 'Publish an approved post on Instagram', 'instagram_manage_insights' => 'See how Instagram posts did', 'read_insights' => 'See how many people a post reached', 'pages_read_user_content' => 'Read comments', 'pages_manage_engagement' => 'Answer a comment after you approve it',
            'pages_messaging' => 'Read messages and answer after you approve it', 'pages_manage_metadata' => 'Open the inbox of your Page', 'instagram_manage_comments' => 'Read and answer comments on Instagram', 'instagram_manage_messages' => 'Read and answer messages on Instagram'],
        'google' => ['https://www.googleapis.com/auth/analytics.readonly' => 'Read Google Analytics', 'https://www.googleapis.com/auth/adwords' => 'Read Google Ads results', 'https://www.googleapis.com/auth/webmasters.readonly' => 'Read search words from Search Console'],
        'linkedin' => ['rw_organization_admin' => 'See the Pages you manage', 'w_organization_social' => 'Publish an approved post'],
        'youtube' => ['https://www.googleapis.com/auth/youtube.readonly' => 'See your channel', 'https://www.googleapis.com/auth/youtube.upload' => 'Upload an approved video'],
        'hubspot' => ['crm.objects.companies.read' => 'Look for a company', 'crm.objects.companies.write' => 'Add or complete a company after you approve it'],
        'pinterest' => ['boards:read' => 'See your boards', 'pins:write' => 'Publish an approved Pin'],
    ];

    /**
     * @param  list<string>|null  $granted  As the website reported it
     * @return list<array{name: string, ok: bool}>|null Null when the website does not tell
     */
    public static function of(string $provider, ?array $granted): ?array
    {
        $needed = self::NEEDED[$provider] ?? [];
        if ($provider === 'google' && ! config('growvia.google.ads')) {
            unset($needed['https://www.googleapis.com/auth/adwords']);
        }
        if ($provider === 'google' && ! config('growvia.google.search')) {
            unset($needed['https://www.googleapis.com/auth/webmasters.readonly']);
        }
        if ($provider === 'meta') {
            $needed = array_intersect_key($needed, array_flip(MetaChannel::scopes()));
        }
        if ($provider === 'shopify' && ! config('growvia.shopify.customers')) {
            unset($needed['read_customers']);
        }
        if (! $needed || $granted === null) {
            return null;
        }
        // Shopify leaves out the right to read when the right to change was given.
        $has = fn (string $scope) => in_array($scope, $granted, true) || in_array(str_replace('read_', 'write_', $scope), $granted, true);

        return array_map(fn ($scope, $name) => ['name' => $name, 'ok' => $has($scope)], array_keys($needed), $needed);
    }
}
