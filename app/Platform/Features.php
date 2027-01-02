<?php

namespace App\Platform;

use App\Models\Tenant;

/** Parts of the app a super admin can switch off, or give only to some plans or chosen customers. */
class Features
{
    /** Key => name and what customers lose without it. */
    public const LIST = [
        'alone' => ['Work alone within limits', 'The agent may publish and change things without asking, inside the limits of the owner'],
        'prices' => ['Price changes', 'Changing a price in the shop after approval'],
        'markets' => ['Marketplace reports', 'Uploading order, stock, return and view reports from Amazon, Flipkart, Meesho and others'],
        'catalogue' => ['One catalogue', 'The same product on several channels, sets, texts for each marketplace and changing many titles'],
        'enquiries' => ['Enquiries from buyers', 'IndiaMART and contact form enquiries in one list, with answer drafts'],
        'visibility' => ['Are products seen?', 'How often products are shown, opened and bought on each marketplace'],
        'reviews' => ['What buyers say', 'Reviews sorted by topic, with answer drafts'],
        'stockreturns' => ['Stock and returns', 'What runs out, what stands still, why products come back, and orders sent late or cancelled'],
        'social' => ['Comments, messages and likes', 'How posts did on Facebook, Instagram, YouTube, Pinterest and LinkedIn, and answers to people who write on Facebook and Instagram'],
        'promotions' => ['Offers', 'Planning an offer and seeing what it costs before it starts'],
        'files' => ['Files', 'All pictures with who made them and where they may be used'],
        'brief' => ['Daily briefing', 'A few lines every morning: how yesterday went and what needs somebody today'],
        'problems' => ['Problems and reasons', 'A list of what is different than usual, who takes care of it, and why sales went up or down'],
        'forecast' => ['Forecast, chances and risks', 'What the next 30 days may bring, where more is possible, what may go wrong, and help with decisions'],
        'money' => ['Money in the bank', 'Whether the money in the bank is enough for the next 30 days'],
        'ideas' => ['New products', 'Ideas for new products and small markets, and search words without a product'],
        'suppliers' => ['Suppliers', 'Offers side by side, and how often each supplier delivered on time'],
        'launch' => ['Launch plans', 'A plan for a new product with money, steps and a look after 14 and 30 days'],
        'countries' => ['Countries', 'Where the products could sell next, with costs and papers the owner looked up'],
        'documents' => ['Invoices and offers', 'Reading invoices and offers of suppliers on this server, without AI, and taking over the costs'],
        'connected' => ['How things connect', 'Suppliers, places, ads and buyers of one product on one page, and what a late delivery would touch'],
        'meetings' => ['Meeting notes', 'Finding decisions and tasks in meeting notes, which a person then confirms'],
        'phone' => ['Messages on the phone', 'Messages on phones and computers about problems and approvals, without words passing other companies'],
        'voice' => ['Talking', 'Asking by voice, answers read aloud, and preparing the pause of an ad by saying it'],
        'rates' => ['One currency', 'Adding up sales in several currencies with the daily rates of the European Central Bank'],
        'plan' => ['Weekly plan', 'A plan for each week with the tasks that help most'],
        'watch' => ['Watching other shops', 'A weekly look at the public pages of chosen shops'],
        'pages' => ['Google check', 'Checking the own shop pages for search engines'],
        'profit' => ['Profit and planning', 'What stays of all sales, “what if” with three outcomes, and the model of the shop behind it'],
        'targets' => ['Goals and plans', 'Goals for a month, a shop or a product, a plan from the best chances, and a look back every Monday'],
        'share' => ['Sharing out the ad budget', 'Moving ad money between campaigns on paper, and asking for all changes at once'],
        'ads' => ['Ads page', 'The ads of Meta, Google and marketplaces side by side, with warnings'],
        'brandcheck' => ['Brand check', 'Whether all texts follow the own rules, and how similar shops present themselves'],
        'adchange' => ['Changing ads', 'Switching a campaign off or on and changing its daily budget, after approval'],
        'adstart' => ['Starting ads', 'Making a new campaign for a product on Google or Meta, after approval and inside the planned amount'],
        'search' => ['Google search words', 'What people typed into Google before they saw the shop'],
        'review' => ['Product page check', 'Why visitors may not buy on a product page'],
        'long' => ['Blog posts, landing pages and video scripts', 'Long texts that use 2 or 3 AI credits each'],
        'splits' => ['Page tests', 'Half of the visitors of a product page see a new title or line, and their orders decide'],
        'hooks' => ['Automations started from outside', 'Another system can start an automation with a secret web address'],
        'returning' => ['Returning customers', 'Who buys again, groups of customers, e-mails to one group, and whether e-mails arrive'],
        'automails' => ['Automatic e-mails', 'Welcome, forgotten basket, thank you, time for more and win-back'],
        'crm' => ['Companies to HubSpot', 'Sending a company from the Lead Finder to HubSpot, after approval'],
        'video' => ['Videos to YouTube', 'Adding the finished film to a video script and uploading it after approval'],
        'film' => ['Films made by AI', 'A short film for a video script, from a description and a photo of the product'],
        'ask' => ['Questions about the shop', 'Answers to questions from the figures of the shop'],
    ];

    /** Who has it: all, off, chosen or "plans:" with their short names. */
    public const PATTERN = '/^(all|off|chosen|plans:[a-z0-9-]+(,[a-z0-9-]+)*)$/';

    public static function on(string $key, Tenant $tenant): bool
    {
        $who = config("growvia.features.{$key}", 'all');
        $root = $tenant->root()->loadMissing('plan'); // An agency and its clients have the same parts.
        $own = $root->features[$key] ?? null;

        return match (true) {
            $who === 'off' => false,
            $own !== null => (bool) $own,
            $who === 'chosen' => false,
            str_starts_with($who, 'plans:') => in_array($root->plan->slug, explode(',', substr($who, 6)), true),
            default => true,
        };
    }

    /** @return list<string> */
    public static function of(Tenant $tenant): array
    {
        return array_values(array_filter(array_keys(self::LIST), fn ($key) => self::on($key, $tenant)));
    }
}
