<?php

namespace App\Reports;

use App\Models\ChannelAccount;

/** How many visitors reach each step until they buy, as Google Analytics counts them. */
class Funnel
{
    /** Event of Google Analytics => its name here. */
    public const STEPS = ['session_start' => 'Came to your shop', 'view_item' => 'Looked at a product', 'add_to_cart' => 'Put something in the basket', 'begin_checkout' => 'Went to the checkout', 'purchase' => 'Bought'];

    private const TIPS = [
        'view_item' => ['Show your best products at the top of the start page.', 'Let ads and posts lead to the product, not to the start page.'],
        'add_to_cart' => ['Look at the price, the first picture and the delivery time on your most visited products.', 'Open the product page check. It names what may stop buyers.'],
        'begin_checkout' => ['Show the delivery cost before the checkout. A surprise there makes people leave.', 'Switch on the e-mail for forgotten baskets.'],
        'purchase' => ['Buy something yourself on a phone and look where it gets difficult.', 'Offer the ways to pay your buyers use, such as UPI or cash on delivery.'],
    ];

    /** With fewer people at a step, the share of those who go on is chance. */
    private const ENOUGH = 50;

    public static function show(): ?array
    {
        $data = ChannelAccount::where('provider', 'google')->where('status', '!=', 'disconnected')->whereNotNull('funnel')->orderByDesc('synced_at')->first(['funnel'])?->funnel;
        if (! $data) {
            return null;
        }
        $rows = [];
        $last = null;
        foreach (self::STEPS as $key => $name) {
            $n = $data['now'][$key] ?? 0;
            if (! $n) {
                $rows[] = ['key' => $key, 'name' => $name, 'people' => null, 'share' => null, 'share_before' => null];

                continue;
            }
            $part = fn (string $when) => $last && ($data[$when][$last] ?? 0) >= self::ENOUGH && isset($data[$when][$key]) ? round(100 * $data[$when][$key] / $data[$when][$last], 1) : null;
            // A step Google counted more often than the one before says nothing about leaving.
            $share = ($s = $part('now')) !== null && $s <= 100 ? $s : null;
            $rows[] = ['key' => $key, 'name' => $name, 'people' => $n, 'share' => $share, 'share_before' => $share !== null && ($b = $part('before')) !== null && $b <= 100 ? $b : null];
            $last = $key;
        }
        $fell = collect($rows)->filter(fn ($r) => $r['share_before'] && $r['share'] < 0.8 * $r['share_before'])->sortBy(fn ($r) => $r['share'] / $r['share_before'])->first();

        return ['steps' => $rows, 'fell' => $fell ? $fell['key'] : null, 'tips' => self::TIPS, 'read_at' => $data['read_at']];
    }
}
