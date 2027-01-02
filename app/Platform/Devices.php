<?php

namespace App\Platform;

use App\Models\PushDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Where a person is signed in to the workspace side. */
class Devices
{
    public static function of(User $user, Request $request): array
    {
        $now = $request->session()->getId();

        return self::rows($user)->map(fn ($s) => ['name' => self::name((string) $s->user_agent), 'address' => $s->ip_address, 'last_at' => date(DATE_ATOM, $s->last_activity), 'this' => $s->id === $now])
            ->sortByDesc('this')->values()->all();
    }

    /** Ends every other sign-in. A new remember token stops devices that wanted to stay signed in. */
    public static function signOutOthers(User $user, Request $request): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        PushDevice::acrossTenants()->where('user_id', $user->id)->delete(); // A lost phone gets no more messages either.
        $ended = self::end($user, $request->session()->getId());
        $guard = Auth::guard('web');
        if ($request->cookies->has($guard->getRecallerName())) {
            $guard->login($user, true); // This device stays remembered, with the new token.
        }

        return $ended;
    }

    public static function end(User $user, ?string $except = null): int
    {
        return DB::table('sessions')->whereIn('id', self::rows($user)->pluck('id')->reject(fn ($id) => $id === $except))->delete();
    }

    /**
     * The table also holds sign-ins of super admins, whose numbers can be the same as those of users.
     * Only the session itself says for which side it is.
     */
    private static function rows(User $user): Collection
    {
        $key = Auth::guard('web')->getName();

        return DB::table('sessions')->where('user_id', $user->id)->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp())->latest('last_activity')->limit(100)->get()
            ->filter(fn ($s) => (int) (json_decode((string) base64_decode($s->payload), true)[$key] ?? 0) === $user->id)->values();
    }

    public static function name(string $agent): string
    {
        $first = fn (array $names, string $other) => $names[array_find_key($names, fn ($name, $sign) => str_contains($agent, $sign)) ?? ''] ?? $other;

        return $first(['Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'Chrome' => 'Chrome', 'CriOS' => 'Chrome', 'Safari' => 'Safari'], 'Unknown browser')
            .' on '.$first(['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'Mac', 'CrOS' => 'Chromebook', 'Linux' => 'Linux'], 'an unknown device');
    }
}
