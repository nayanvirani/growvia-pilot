<?php

namespace App\Platform;

use App\Support\UserError;

/** Which stores and channels a super admin has switched on and fully set up. */
class Providers
{
    public const STORES = ['shopify', 'woocommerce', 'etsy', 'alibaba', 'amazon', 'flipkart', 'ebay'];

    public const CHANNELS = ['meta', 'google', 'pinterest', 'mailchimp', 'klaviyo', 'linkedin', 'youtube', 'hubspot', 'amazonads'];

    /** Connected with a key or password of the customer, and read by a job of its own. */
    public const OWN_KEY = ['indiamart', 'mailbox'];

    /** Connected by signing in at the other website. */
    public const SIGN_IN = ['shopify', 'etsy', 'alibaba', 'amazon', 'flipkart', 'ebay', ...self::CHANNELS];

    private const NAMES = ['shopify' => 'Shopify', 'woocommerce' => 'WooCommerce', 'etsy' => 'Etsy', 'alibaba' => 'Alibaba.com', 'amazon' => 'Amazon', 'amazonads' => 'Amazon ads', 'flipkart' => 'Flipkart', 'ebay' => 'eBay', 'indiamart' => 'IndiaMART', 'mailbox' => 'Your mailbox', 'meta' => 'Facebook', 'google' => 'Google', 'pinterest' => 'Pinterest', 'mailchimp' => 'Mailchimp', 'klaviyo' => 'Klaviyo', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'hubspot' => 'HubSpot', 'directory' => 'The business directory'];

    public static function configured(string $provider): bool
    {
        $config = config("growvia.{$provider}");

        return match ($provider) {
            'woocommerce', 'indiamart', 'mailbox' => true, // Each customer brings their own key.
            'amazon' => $config['app_id'] && $config['client_id'] && $config['client_secret'],
            'ebay' => $config['ru_name'] && $config['client_id'] && $config['client_secret'],
            'directory' => (bool) $config['endpoint'],
            default => $config['client_id'] && $config['client_secret'],
        };
    }

    public static function ready(string $provider): bool
    {
        return config("growvia.{$provider}.enabled") && self::configured($provider);
    }

    public static function name(string $provider): string
    {
        return self::NAMES[$provider] ?? ucfirst($provider);
    }

    /** @return array<string, bool> */
    public static function all(): array
    {
        return array_map(self::ready(...), array_combine(array_keys(self::NAMES), array_keys(self::NAMES)));
    }

    public static function assertReady(string $provider): void
    {
        if (! self::ready($provider)) {
            throw new UserError(self::name($provider).' is not switched on yet. Ask your provider to set it up.');
        }
    }
}
