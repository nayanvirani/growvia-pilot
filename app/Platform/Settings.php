<?php

namespace App\Platform;

use App\Models\Plan;
use App\Models\PlatformSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;

/**
 * Every value a super admin can change. Field keys are config paths: stored values are laid over the
 * config files, so the rest of the code keeps reading config(). Each group is one encrypted row.
 */
class Settings
{
    /** @var array<string, mixed>|null Config values before any stored value was applied. */
    private static ?array $defaults = null;

    /** @var array<string, array>|null */
    private static ?array $groups = null;

    /** @return array<string, array<string, array>> group => config path => field */
    public static function groups(): array
    {
        $app = fn (string $name) => [
            "growvia.{$name}.enabled" => ['type' => 'bool', 'label' => 'Available to workspaces'],
            "growvia.{$name}.client_id" => ['type' => 'text', 'label' => 'ID'],
            "growvia.{$name}.client_secret" => ['type' => 'secret', 'label' => 'Secret'],
        ];

        $months = fn (string $label) => ['type' => 'int', 'label' => $label, 'max' => 120];

        return self::$groups ??= [
            'general' => [
                'app.name' => ['type' => 'text', 'label' => 'Product name', 'required' => true],
                'growvia.support_email' => ['type' => 'email', 'label' => 'Support e-mail'],
                'growvia.registration_open' => ['type' => 'bool', 'label' => 'Open registration'],
                'growvia.admin_2fa' => ['type' => 'bool', 'label' => 'Two-step sign-in for super admins'],
                'growvia.feedback_ask' => ['type' => 'bool', 'label' => 'Ask customers for feedback'],
                'growvia.low_stock_threshold' => ['type' => 'int', 'label' => 'Low stock level', 'max' => 100000],
            ],
            'site' => [
                'growvia.site.enabled' => ['type' => 'bool', 'label' => 'Public start page'],
                'growvia.site.headline' => ['type' => 'text', 'label' => 'Headline', 'required' => true],
                'growvia.site.intro' => ['type' => 'long', 'label' => 'Introduction'],
            ],
            'billing' => [
                'growvia.billing.trial_days' => ['type' => 'int', 'label' => 'Trial days', 'max' => 365],
                'growvia.billing.trial_plan' => ['type' => 'plan', 'label' => 'Trial plan', 'required' => true],
                'growvia.billing.reminder_days' => ['type' => 'int', 'label' => 'Reminder days', 'max' => 60],
                'growvia.billing.grace_days' => ['type' => 'int', 'label' => 'Grace days', 'max' => 90],
                'growvia.billing.usd_rate' => ['type' => 'number', 'label' => 'Rupees for one US dollar'],
                'growvia.billing.instructions' => ['type' => 'long', 'label' => 'How to pay'],
                'growvia.billing.receipt_from' => ['type' => 'long', 'label' => 'Your details on receipts'],
            ],
            'mail' => [
                'mail.from.name' => ['type' => 'text', 'label' => 'From name', 'required' => true],
                'mail.from.address' => ['type' => 'email', 'label' => 'From address', 'required' => true],
            ],
            'ai' => [
                'growvia.ai.when_resting' => ['type' => 'choice', 'label' => 'When every provider rests', 'options' => ['wait', 'template']],
                'growvia.ai.protect_personal' => ['type' => 'bool', 'label' => 'Keep customer details away from free tiers that may train on them'],
            ],
            'routing' => array_combine(array_map(fn ($k) => "growvia.ai.route.{$k}", ['simple', 'texts', 'plans']), array_map(fn ($l) => ['type' => 'choice', 'label' => $l, 'options' => ['order', 'cheap', 'paid', 'strong']], ['Simple work', 'Texts for customers', 'Plans and hard questions'])),
            'features' => array_combine(array_map(fn ($k) => "growvia.features.{$k}", array_keys(Features::LIST)), array_map(fn ($f) => ['type' => 'feature', 'label' => $f[0], 'required' => true, 'pattern' => Features::PATTERN], array_values(Features::LIST))),
            'emergency' => ['growvia.stopped' => ['type' => 'bool', 'label' => 'All AI work stopped']],
            'pictures' => ['growvia.ai.picture_credits' => ['type' => 'int', 'label' => 'AI credits for one picture', 'min' => 1, 'max' => 100]],
            'films' => ['growvia.ai.film_credits' => ['type' => 'int', 'label' => 'AI credits for 5 seconds of film', 'min' => 1, 'max' => 1000]],
            'privacy' => [
                'growvia.retention.leads' => $months('Months to keep companies nobody works with'),
                'growvia.retention.contacts' => $months('Months to keep customers'),
                'growvia.retention.orders' => $months('Months to keep orders'),
                'growvia.retention.activity' => $months('Months to keep activity and notices'),
                'growvia.retention.ai' => $months('Months to keep AI records'),
                'growvia.approval_days' => ['type' => 'int', 'label' => 'Days to wait for a decision', 'min' => 0, 'max' => 365],
            ],
            'backup' => [
                'growvia.backup.enabled' => ['type' => 'bool', 'label' => 'Nightly backup'],
                'growvia.backup.keep' => ['type' => 'int', 'label' => 'Backups to keep', 'min' => 1, 'max' => 90],
            ],
            'agent' => [
                'growvia.agent.enabled' => ['type' => 'bool', 'label' => 'AI agent'],
                'growvia.agent.max_credits' => ['type' => 'int', 'label' => 'AI credits for one setup', 'min' => 5, 'max' => 1000],
                'growvia.agent.max_cost' => ['type' => 'number', 'label' => 'Cost for one setup'],
                'growvia.agent.max_parallel' => ['type' => 'int', 'label' => 'Setups at the same time', 'min' => 1, 'max' => 50],
                'growvia.agent.max_steps' => ['type' => 'int', 'label' => 'Steps in one plan', 'min' => 2, 'max' => 10],
                'growvia.agent.max_minutes' => ['type' => 'int', 'label' => 'Minutes of work for one job', 'min' => 2, 'max' => 240],
                'growvia.agent.search' => ['type' => 'choice', 'label' => 'Web search', 'options' => ['off', 'ai', 'brave', 'tavily', 'searxng']],
                'growvia.agent.search_url' => ['type' => 'url', 'label' => 'SearXNG address'],
                'growvia.agent.search_key' => ['type' => 'secret', 'label' => 'Search key'],
            ],
            'shopify' => $app('shopify') + [
                'growvia.shopify.version' => ['type' => 'text', 'label' => 'API version', 'required' => true, 'pattern' => '/^\d{4}-\d{2}$/'],
                'growvia.shopify.customers' => ['type' => 'bool', 'label' => 'Recognise returning customers'],
                'growvia.shopify.scopes' => ['type' => 'text', 'label' => 'Scopes', 'required' => true],
            ],
            'woocommerce' => ['growvia.woocommerce.enabled' => ['type' => 'bool', 'label' => 'Available to workspaces']],
            'etsy' => $app('etsy'),
            'alibaba' => $app('alibaba') + [
                'growvia.alibaba.gateway' => ['type' => 'url', 'label' => 'API gateway', 'required' => true],
                'growvia.alibaba.authorize_url' => ['type' => 'url', 'label' => 'Authorization page', 'required' => true],
            ],
            'amazon' => $app('amazon') + [
                'growvia.amazon.app_id' => ['type' => 'text', 'label' => 'App ID', 'pattern' => '/^amzn1\.sp\.solution\.[\w-]+$/'],
                'growvia.amazon.draft' => ['type' => 'bool', 'label' => 'The app is still a draft at Amazon'],
            ],
            'amazonads' => $app('amazonads'),
            'flipkart' => $app('flipkart'),
            'ebay' => $app('ebay') + ['growvia.ebay.ru_name' => ['type' => 'text', 'label' => 'RuName']],
            'mailbox' => ['growvia.mailbox.enabled' => ['type' => 'bool', 'label' => 'Available to workspaces']],
            'indiamart' => ['growvia.indiamart.enabled' => ['type' => 'bool', 'label' => 'Available to workspaces']],
            'access' => array_combine(array_map(fn ($k) => "growvia.access.{$k}", array_keys(config('growvia.access'))), array_map(fn ($k) => ['type' => 'choice', 'label' => Providers::name($k), 'options' => ['not_started', 'waiting', 'accepted', 'refused']], array_keys(config('growvia.access')))),
            'webhooks' => ['growvia.webhook_base_url' => ['type' => 'url', 'label' => 'Public HTTPS address']],
            'meta' => $app('meta') + ['growvia.meta.version' => ['type' => 'text', 'label' => 'Graph API version', 'required' => true, 'pattern' => '/^v\d+\.\d+$/'], 'growvia.meta.ads_write' => ['type' => 'bool', 'label' => 'Change ads after approval'],
                'growvia.meta.instagram' => ['type' => 'bool', 'label' => 'Instagram posts'], 'growvia.meta.inbox' => ['type' => 'bool', 'label' => 'Comments and messages']],
            'google' => $app('google') + [
                'growvia.google.ads' => ['type' => 'bool', 'label' => 'Google Ads results'],
                'growvia.google.ads_write' => ['type' => 'bool', 'label' => 'Change ads after approval'],
                'growvia.google.search' => ['type' => 'bool', 'label' => 'Search words from Search Console'],
                'growvia.google.ads_version' => ['type' => 'text', 'label' => 'Google Ads API version', 'required' => true, 'pattern' => '/^v\d+$/'],
            ],
            'pinterest' => $app('pinterest') + ['growvia.pinterest.base_url' => ['type' => 'url', 'label' => 'API address', 'required' => true]],
            'mailchimp' => $app('mailchimp'),
            'klaviyo' => $app('klaviyo') + ['growvia.klaviyo.version' => ['type' => 'text', 'label' => 'API version', 'required' => true, 'pattern' => '/^\d{4}-\d{2}-\d{2}$/']],
            'linkedin' => $app('linkedin') + ['growvia.linkedin.version' => ['type' => 'text', 'label' => 'API version', 'required' => true, 'pattern' => '/^20\d{4}$/']],
            'youtube' => $app('youtube') + ['growvia.youtube.max_mb' => ['type' => 'int', 'label' => 'Largest video in MB', 'min' => 10, 'max' => 2000]],
            'hubspot' => $app('hubspot') + ['growvia.hubspot.version' => ['type' => 'text', 'label' => 'API version', 'required' => true, 'pattern' => '/^\d{4}-\d{2}$/']],
            'directory' => [
                'growvia.directory.enabled' => ['type' => 'bool', 'label' => 'Available to workspaces'],
                'growvia.directory.endpoint' => ['type' => 'url', 'label' => 'Overpass address'],
            ],
        ];
    }

    /** Lays stored values over the config. Workers call this again before each job. */
    public static function apply(): void
    {
        $keys = array_keys(array_merge(...array_values(self::groups())));
        self::$defaults ??= array_combine($keys, array_map(fn ($k) => config($k), $keys));
        try {
            $rows = PlatformSetting::all();
        } catch (QueryException) {
            return; // Not migrated yet.
        }
        $stored = [];
        foreach ($rows as $row) {
            try {
                $stored += $row->values;
            } catch (DecryptException) {
                // APP_KEY changed: these values have to be entered again.
            }
        }
        config(array_replace(self::$defaults, array_intersect_key($stored, self::$defaults)));
    }

    /** @param array<string, mixed> $values Validated values by config path */
    public static function save(string $group, array $values): void
    {
        $row = PlatformSetting::find($group);
        try {
            $before = $row?->values ?? [];
        } catch (DecryptException) {
            $before = [];
        }
        PlatformSetting::updateOrCreate(['group' => $group], ['values' => array_replace($before, $values)]);
        self::apply();
    }

    /** Values for the admin screens. Secrets are reported as set or not set, never returned. */
    public static function show(): array
    {
        $out = [];
        foreach (self::groups() as $id => $fields) {
            foreach ($fields as $key => $field) {
                $value = config($key);
                $out[$id][$key] = $field['type'] === 'secret' ? ['set' => ! in_array($value, [null, ''], true)] : $value;
            }
        }

        return $out;
    }

    /** @return list<mixed> Laravel rules for one field */
    public static function rules(array $field): array
    {
        return [($field['required'] ?? false) ? 'required' : 'nullable', ...match ($field['type']) {
            'bool' => ['boolean'],
            'int' => ['required', 'integer', 'min:'.($field['min'] ?? 0), "max:{$field['max']}"],
            'number' => ['required', 'numeric', 'min:0', 'max:100000'],
            'email' => ['email', 'max:190'],
            'url' => ['url:https', 'max:255'],
            'choice' => ['required', 'in:'.implode(',', $field['options'])],
            'plan' => ['in:'.Plan::where('active', true)->pluck('slug')->implode(',')],
            'long' => ['string', 'max:3000'],
            default => ['string', 'max:500', ...(isset($field['pattern']) ? ["regex:{$field['pattern']}"] : [])],
        }];
    }
}
