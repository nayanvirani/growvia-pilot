<?php

namespace App\Contacts;

use App\Models\CampaignMetric;
use App\Platform\Features;
use App\Support\Audit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;

/** Whether e-mails arrive. Mailbox providers block a sender whose e-mails bounce or are marked as spam too often. */
class MailHealth
{
    /** Google and Yahoo ask every sender to stay below 0.3% complaints, and better below 0.1%. */
    private const COMPLAINTS = [0.1, 0.3];

    /** From here on the services themselves warn a sender. */
    private const BOUNCES = [2, 5];

    /** With fewer e-mails one single complaint would already look bad. */
    private const ENOUGH = 200;

    /** @return array{sent: int, bounced: int, complaints: int, bounced_share: ?float, complaint_share: ?float, state: string, tips: list<string>, worst: list<array>}|null Last 30 days */
    public static function show(): ?array
    {
        $rows = CampaignMetric::whereIn('source', ['mailchimp', 'klaviyo'])->get(['campaign_name', 'figures'])->filter(fn ($m) => isset($m->figures['bounced'], $m->figures['complaints']));
        $sum = fn (string $key) => (int) $rows->sum(fn ($m) => $m->figures[$key] ?? 0);
        [$sent, $bounced, $complaints] = [$sum('sent'), $sum('bounced'), $sum('complaints')];
        if (! $sent) {
            return null;
        }
        $enough = $sent >= self::ENOUGH;
        $share = fn (int $n) => $enough ? round(100 * $n / $sent, 2) : null;
        $level = fn (?float $n, array $limits) => match (true) {
            $n === null || $n < $limits[0] => 0, $n < $limits[1] => 1, default => 2
        };
        [$b, $c] = [$level($share($bounced), self::BOUNCES), $level($share($complaints), self::COMPLAINTS)];

        return [
            'sent' => $sent, 'bounced' => $bounced, 'complaints' => $complaints, 'bounced_share' => $share($bounced), 'complaint_share' => $share($complaints),
            'state' => ! $enough ? 'few' : ['good', 'watch', 'bad'][max($b, $c)],
            'tips' => array_values(array_filter([
                $b ? 'Remove old addresses, and never add bought or guessed ones. Your e-mail service stops writing to those that do not exist.' : null,
                $b ? 'Confirm your own domain in your e-mail service, so that mailboxes trust the sender.' : null,
                $c ? 'Write less often, and only to people who agreed. Somebody who does not remember you presses “spam”.' : null,
                $c ? 'Keep the unsubscribe link easy to see. Leaving is better than a complaint.' : null,
            ])),
            'worst' => $rows->filter(fn ($m) => $m->figures['bounced'] || $m->figures['complaints'])->sortByDesc(fn ($m) => 20 * $m->figures['complaints'] + $m->figures['bounced'])->take(5)
                ->map(fn ($m) => ['name' => $m->campaign_name, 'sent' => (int) $m->figures['sent'], 'bounced' => (int) $m->figures['bounced'], 'complaints' => (int) $m->figures['complaints']])->values()->all(),
        ];
    }

    /** After new figures came in. Told at most every two weeks. */
    public static function warn(): void
    {
        $tenant = app(TenantContext::class)->tenant();
        $now = Features::on('returning', $tenant) ? self::show() : null;
        if (($now['state'] ?? '') === 'bad' && Cache::add("mail-health:{$tenant->id}", 1, now()->addDays(14))) {
            Audit::alert('Too many of your e-mails do not arrive or are marked as spam. Look at it before you send the next one.', 'error', '/customers/arrive');
        }
    }
}
