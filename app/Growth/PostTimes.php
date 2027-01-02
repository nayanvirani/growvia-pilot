<?php

namespace App\Growth;

use App\Models\ContentItem;
use App\Models\Tenant;

/** On which day and at what time the own posts did best, for each network. */
class PostTimes
{
    /** Fewer posts say nothing, and below the second number it may be chance. */
    private const LEAST = 8;

    private const MANY = 20;

    private const HOURS = 3;

    private const NETWORKS = ['pinterest' => 'Pinterest', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube'];

    /** @return list<array{network: string, posts: int, day: ?int, from: ?int, until: ?int, times: ?float, few: bool}> */
    public static function best(Tenant $tenant): array
    {
        $posts = ContentItem::where('status', 'published')->whereNotNull('results')->where('published_at', '>=', now()->subYear())->where('published_at', '<=', now()->subDays(3))->latest('id')->limit(1000)->get(['published_at', 'results', 'destination']);

        return $posts->groupBy(fn ($p) => self::network($p))->forget('')->map(function ($g, $network) use ($tenant) {
            // People who saw it, or what they did when the network does not tell. Never both in one comparison.
            $seen = $g->every(fn ($p) => isset($p->results['reach']));
            $points = fn ($p) => $seen ? (float) $p->results['reach'] : (float) $p->results['likes'] + 2 * $p->results['comments'] + 2 * $p->results['shares'];
            $usual = $g->avg($points);
            $best = $g->count() < self::LEAST || ! $usual ? null : $g->groupBy(function ($p) use ($tenant) {
                $at = $p->published_at->copy()->setTimezone($tenant->timezone);

                return $at->dayOfWeekIso.':'.intdiv($at->hour, self::HOURS) * self::HOURS;
            })->filter(fn ($x) => $x->count() >= 2)->map(fn ($x) => $x->avg($points) / $usual)->filter(fn ($x) => $x > 1.1)->sortDesc();
            [$day, $from] = $best?->isNotEmpty() ? array_map(intval(...), explode(':', $best->keys()->first())) : [null, null];

            return ['network' => $network, 'posts' => $g->count(), 'day' => $day, 'from' => $from, 'until' => $from === null ? null : $from + self::HOURS, 'times' => $day ? round($best->first(), 1) : null, 'few' => $g->count() < self::MANY];
        })->sortByDesc('posts')->values()->all();
    }

    /** Facebook and Instagram share one account and are told apart by the number of the place. */
    private static function network(ContentItem $p): string
    {
        $provider = $p->destination['provider'] ?? '';
        if ($provider === 'meta') {
            return str_starts_with($p->destination['target'] ?? '', 'ig:') ? 'Instagram' : 'Facebook';
        }

        return self::NETWORKS[$provider] ?? '';
    }
}
