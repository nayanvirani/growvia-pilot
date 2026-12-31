<?php

namespace App\Platform;

use App\Models\Approval;
use App\Models\ChannelAccount;
use App\Models\Integration;
use App\Models\Store;
use App\Models\Tenant;
use App\Notifications\ConnectionBroken;
use App\Notifications\ConnectionEnding;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/** Shops and channels that stopped working. Each problem is told once in the app and once by e-mail, not every hour. */
class Trouble
{
    /** A shop that only does not answer often recovers by itself, so its e-mail waits this long. */
    private const PATIENCE_HOURS = 24;

    /** Some sign-ins, such as Facebook's after 60 days, end and only a person can renew them. */
    private const NOTICE_DAYS = 7;

    /** For a connection that works, or that was just made again. */
    public const FINE = ['failing_since' => null, 'told_at' => null, 'mailed_at' => null];

    public static function began(Integration|ChannelAccount $c): void
    {
        $c->newQuery()->whereKey($c->id)->whereNull('failing_since')->update(['failing_since' => now(), 'mailed_at' => null]);
    }

    /** Two jobs can fail at the same moment, so the first one claims the notice. */
    public static function tell(Integration|ChannelAccount $c, string $message, string $link): void
    {
        self::began($c);
        if ($c->newQuery()->whereKey($c->id)->whereNull('told_at')->update(['told_at' => now()])) {
            Audit::alert($message, 'error', $link);
        }
    }

    public static function over(Integration|ChannelAccount $c, string $name, string $link): void
    {
        if ($c->newQuery()->whereKey($c->id)->whereNotNull('told_at')->update(self::FINE)) {
            Audit::alert("{$name} works again.", 'info', $link);
        } else {
            $c->newQuery()->whereKey($c->id)->whereNotNull('failing_since')->update(self::FINE);
        }
    }

    /** What must be connected again, for the banner on every page. */
    public static function broken(): Collection
    {
        return Store::where('status', 'needs_reconnect')->get(['name', 'platform'])->map(fn ($s) => ['name' => $s->name, 'provider' => $s->platform])
            ->concat(ChannelAccount::where('status', 'needs_reconnect')->get(['name', 'provider'])->map(fn ($c) => ['name' => Providers::name($c->provider).", {$c->name}", 'provider' => $c->provider]))->values();
    }

    /** Workspaces with something to write about. */
    public static function due(): Collection
    {
        $new = fn (string $model) => $model::acrossTenants()->whereNull('mailed_at');

        return $new(Integration::class)->whereNotNull('failing_since')->pluck('tenant_id')
            ->concat($new(ChannelAccount::class)->where(fn ($q) => $q->whereNotNull('failing_since')->orWhere('expires_at', '<=', now()->addDays(self::NOTICE_DAYS)))->pluck('tenant_id'))->unique()->values();
    }

    /** One e-mail for everything that broke since the last one, or that ends soon. */
    public static function mail(Tenant $tenant): void
    {
        $long = now()->subHours(self::PATIENCE_HOURS);
        $new = fn (string $model) => $model::whereNotNull('failing_since')->whereNull('mailed_at');
        $shops = $new(Integration::class)->with('store')->whereHas('store', fn ($q) => $q->where('status', 'needs_reconnect')->orWhere(fn ($w) => $w->where('status', 'connected')->where('integrations.failing_since', '<=', $long)))->get();
        $channels = $new(ChannelAccount::class)->where(fn ($q) => $q->where('status', 'needs_reconnect')->orWhere('failing_since', '<=', $long))->get();
        ChannelAccount::where('status', 'connected')->whereNull('failing_since')->whereNull('mailed_at')->whereBetween('expires_at', [now(), now()->addDays(self::NOTICE_DAYS)])->get()
            ->filter(fn ($c) => empty($c->credentials['refresh_token']))->each(function ($c) use ($tenant) {
                $c->update(['mailed_at' => now()]);
                $text = Providers::name($c->provider)." ends its connection on {$c->expires_at->copy()->setTimezone($tenant->timezone)->format('j M Y')}. Connect it again before that day.";
                Audit::alert($text, 'info', "/connect/{$c->provider}");
                Notification::send($tenant->managers()->get(), (new ConnectionEnding($tenant->name, $text, $c->provider))->brandedFor($tenant));
            });
        if ($shops->isEmpty() && $channels->isEmpty()) {
            return;
        }
        // First, so a failure is not repeated every hour.
        Integration::whereKey($shops->modelKeys())->update(['mailed_at' => now()]);
        ChannelAccount::whereKey($channels->modelKeys())->update(['mailed_at' => now()]);
        $lines = $shops->map(fn ($i) => "{$i->store->name}: {$i->last_error}")->concat($channels->map(fn ($c) => Providers::name($c->provider).", {$c->name}: {$c->last_error}"))->values()->all();
        $again = $channels->where('status', 'needs_reconnect')->pluck('provider')->when($shops->contains(fn ($i) => $i->store->status === 'needs_reconnect'), fn ($all) => $all->push('store'));
        $waiting = Approval::whereIn('status', ['waiting', 'approved'])->whereIn('needs', $again)->count();
        Notification::send($tenant->managers()->get(), (new ConnectionBroken($tenant->name, $lines, $again->isNotEmpty(), $waiting))->brandedFor($tenant));
    }
}
