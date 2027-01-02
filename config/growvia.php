<?php

// Defaults only. Super admins change these at /admin; the values are stored encrypted in the
// database (App\Platform\Settings) and laid over this file, so all code reads config().
return [
    // Role => abilities. "*" grants everything.
    'roles' => [
        'owner' => ['*'],
        'admin' => ['workspace.manage', 'members.manage', 'stores.manage', 'content.write', 'workflows.manage', 'approvals.review', 'data.export', 'audit.view'],
        'approver' => ['approvals.review'],
        'marketer' => ['content.write', 'workflows.manage', 'data.export'],
        'analyst' => ['data.export'],
        'readonly' => [],
    ],

    'support_email' => null,
    'registration_open' => true,
    'admin_2fa' => false,
    'feedback_ask' => true,
    // The page visitors see at the main address before they sign in.
    'site' => [
        'enabled' => true,
        'headline' => 'Better listings, posts and buyer leads for your online shop',
        'intro' => 'An AI agent reads your shop, writes the texts and plans the work. You decide what goes live.',
    ],
    'low_stock_threshold' => 5,
    'webhook_base_url' => null,

    // Stops the AI work of every customer at once.
    'stopped' => false,
    // Who has which part of the app. See App\Platform\Features.
    'features' => ['alone' => 'all', 'markets' => 'all', 'catalogue' => 'all', 'enquiries' => 'all', 'visibility' => 'all', 'reviews' => 'all', 'stockreturns' => 'all', 'promotions' => 'all', 'files' => 'all', 'prices' => 'all', 'brief' => 'all', 'rates' => 'all', 'plan' => 'all', 'ask' => 'all', 'watch' => 'all', 'pages' => 'all', 'profit' => 'all', 'ads' => 'all', 'adchange' => 'all', 'adstart' => 'all', 'search' => 'all', 'review' => 'all', 'long' => 'all', 'hooks' => 'all', 'splits' => 'all', 'returning' => 'all', 'automails' => 'all'],

    'billing' => ['trial_days' => 14, 'trial_plan' => 'growth', 'grace_days' => 7, 'reminder_days' => 7, 'instructions' => null, 'receipt_from' => null, 'usd_rate' => 0],

    'ai' => [
        // When every provider is resting: "wait" or "template".
        'when_resting' => 'wait',
        'protect_personal' => true,
        // Which provider goes first for each kind of work: order, cheap, paid or strong.
        'route' => ['simple' => 'order', 'texts' => 'order', 'plans' => 'order'],
        'picture_credits' => 5,
        'film_credits' => 25, // For each 5 seconds
    ],

    // Months old data is kept before the nightly clean-up deletes it. 0 keeps it for good.
    // Days after which something nobody decided on is taken off the list. 0 keeps it.
    'approval_days' => 30,

    'retention' => ['leads' => 24, 'contacts' => 0, 'orders' => 0, 'activity' => 24, 'ai' => 13],

    // Nightly copies in storage/app/backups, and how many are kept.
    'backup' => ['enabled' => true, 'keep' => 7],

    'agent' => [
        'enabled' => true,
        'max_credits' => 40,
        'max_cost' => 0.5,
        'max_parallel' => 3,
        'max_steps' => 6,
        'max_minutes' => 30,
        // off, ai (the AI provider's own search), brave, tavily or searxng
        'search' => 'off',
        'search_url' => null,
        'search_key' => null,
    ],

    'shopify' => ['enabled' => true, 'client_id' => null, 'client_secret' => null, 'version' => '2026-10', 'customers' => false, 'scopes' => 'read_products,write_products,read_orders'],
    'woocommerce' => ['enabled' => true],
    'etsy' => ['enabled' => false, 'client_id' => null, 'client_secret' => null],
    'alibaba' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'gateway' => 'https://open-api.alibaba.com', 'authorize_url' => 'https://open-api.alibaba.com/oauth/authorize'],
    'amazon' => ['enabled' => false, 'app_id' => null, 'client_id' => null, 'client_secret' => null, 'draft' => false],
    'amazonads' => ['enabled' => false, 'client_id' => null, 'client_secret' => null],
    'flipkart' => ['enabled' => false, 'client_id' => null, 'client_secret' => null],
    'ebay' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'ru_name' => null],
    'indiamart' => ['enabled' => false],
    'mailbox' => ['enabled' => true],
    // How far the application at each marketplace is: not_started, waiting, accepted or refused
    'access' => ['amazon' => 'not_started', 'flipkart' => 'not_started', 'ebay' => 'not_started', 'meesho' => 'not_started', 'myntra' => 'not_started'],
    'meta' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'version' => 'v27.0', 'ads_write' => false, 'instagram' => false, 'inbox' => false],
    'google' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'ads' => false, 'ads_write' => false, 'search' => false, 'ads_version' => 'v26'],
    'pinterest' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'base_url' => 'https://api.pinterest.com/v5'],
    'mailchimp' => ['enabled' => false, 'client_id' => null, 'client_secret' => null],
    'klaviyo' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'version' => '2026-10-15'],
    'linkedin' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'version' => '202611'],
    'youtube' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'max_mb' => 200],
    'hubspot' => ['enabled' => false, 'client_id' => null, 'client_secret' => null, 'version' => '2026-09'],
    'directory' => ['enabled' => false, 'endpoint' => null],
];
