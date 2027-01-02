<?php

namespace App\Stores;

use App\Jobs\SyncStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * When a platform does not answer for several customers, it is down for everybody. Asking it again and again
 * would use up the tries of every shop, so all of them wait and one of them looks whether it is back.
 */
class Pause
{
    /** Different workspaces that got no answer within an hour. */
    private const MANY = 5;

    private const MINUTES = 15;

    /** Every WooCommerce shop has its own server, so one says nothing about the others. */
    private const OWN_SERVER = ['woocommerce', 'web'];

    public static function until(string $platform): ?CarbonImmutable
    {
        $at = Cache::get("pause:{$platform}");

        return $at && $at > now()->getTimestamp() ? CarbonImmutable::createFromTimestamp($at) : null;
    }

    public static function failed(string $platform, int $tenant): void
    {
        if (in_array($platform, self::OWN_SERVER, true)) {
            return;
        }
        $seen = array_filter(Cache::get("unanswered:{$platform}", []), fn ($at) => $at > now()->subHour()->getTimestamp());
        $seen[$tenant] = now()->getTimestamp();
        Cache::put("unanswered:{$platform}", $seen, 3600);
        if (count($seen) >= self::MANY) {
            Cache::put("pause:{$platform}", now()->addMinutes(self::MINUTES)->getTimestamp(), self::MINUTES * 60);
        }
    }

    public static function worked(string $platform): void
    {
        Cache::forget("unanswered:{$platform}");
        Cache::forget("pause:{$platform}");
    }

    /** Some more seconds, so that waiting shops do not all come back in the same one. */
    public static function spread(int $seconds): int
    {
        return $seconds + random_int(0, max(1, intdiv($seconds, 2)));
    }

    /** @see SyncStore Seconds until a waiting shop may ask again. */
    public static function wait(CarbonImmutable $until): int
    {
        return max(5, (int) ceil(now()->diffInSeconds($until))) + random_int(5, 120);
    }
}
