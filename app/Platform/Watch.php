<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\AiUsage;
use App\Models\ServiceProvider;
use App\Models\Tenant;
use App\Notifications\PlatformNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** What the super admin should know about AI, picture and e-mail providers before customers notice it. */
class Watch
{
    /** A rest for one of these reasons only ends when a person does something. */
    private const NEEDS_PERSON = ['credit used up' => 'has no credit left. Add credit at the provider.', 'key or login rejected' => 'no longer accepts the saved key or login. Enter a new one.'];

    private const NAMES = ['ai' => 'AI', 'image' => 'picture', 'video' => 'film', 'mail' => 'e-mail'];

    private const WAITS = ['ai' => 'New texts and the AI agent wait until then.', 'image' => 'Customers cannot make AI pictures until then.', 'video' => 'Customers cannot make AI films until then.', 'mail' => 'E-mails wait in line until then.'];

    /** Share of a monthly limit that is worth a warning. */
    private const NEARLY = 0.8;

    /** AI credits a workspace must use in a day, and how many times its usual day that must be, to be worth a look. */
    private const MUCH = [50, 5];

    /** @return list<array{key: string, provider: ?int, title: string, text: string, link: string, days: int}> */
    public static function problems(): array
    {
        $found = [];
        foreach (ServiceProvider::where('enabled', true)->orderBy('position')->get()->groupBy('kind') as $kind => $list) {
            $link = "/admin/providers/{$kind}";
            $add = function (string $key, ?int $id, string $title, string $text, int $days) use (&$found, $link) {
                $found[] = ['key' => $key, 'provider' => $id, 'title' => $title, 'text' => $text, 'link' => $link, 'days' => $days];
            };
            $usage = (new ProviderPool($kind))->usage($list->modelKeys());
            $ready = $list->reject->resting();
            $next = $ready->first()?->name;
            foreach ($list as $p) {
                if ($p->resting() && $what = self::NEEDS_PERSON[$p->rest_reason] ?? null) {
                    $add("fix:{$p->id}", $p->id, "{$p->name} needs you", "{$p->name} {$what} ".($next ? "{$next} has taken over." : 'No other provider is ready to take over.'), 3);
                } elseif (! $p->resting() && $text = self::nearly($p, $usage[$p->id])) {
                    $add("soon:{$p->id}:".now()->format('Y-m'), $p->id, "{$p->name} is nearly used up", "{$p->name} has used {$text} this month. ".($ready->count() > 1 ? 'The next provider takes over after that.' : 'No other provider is ready to take over.'), 32);
                }
            }
            $back = $list->min('resting_until');
            if ($ready->isEmpty() && $back->gt(now()->addMinutes(10))) {
                $add("all:{$kind}", null, 'Every '.self::NAMES[$kind].' provider is resting', "The first one is back on {$back->format('j M, H:i')} (UTC). ".self::WAITS[$kind], 1);
            }
            if ($kind === 'ai' && self::personalBlocked($list)) {
                $add('personal', null, 'No AI provider may see customer details', 'Free tiers may use what they receive for training. So messages to buyers are made from simple templates. Add a provider that does not train on your content.', 30);
            }
        }

        return [...$found, ...self::heavy()];
    }

    /** Workspaces that suddenly use far more AI than they did before: a loop, a stolen login or a very busy customer. @return list<array> */
    private static function heavy(): array
    {
        [$day, $month] = [now()->subDay(), now()->subDays(29)];
        $rows = AiUsage::acrossTenants()->where('created_at', '>=', $month)->groupBy('tenant_id')
            ->selectRaw('tenant_id, SUM(CASE WHEN created_at >= ? THEN credits ELSE 0 END) as today, SUM(CASE WHEN created_at < ? THEN credits ELSE 0 END) as earlier', [$day, $day])->toBase()->get()
            ->filter(fn ($r) => $r->today >= self::MUCH[0] && $r->today >= self::MUCH[1] * $r->earlier / 28);
        $names = Tenant::whereIn('id', $rows->pluck('tenant_id'))->where('created_at', '<', now()->subDays(7))->pluck('name', 'id'); // The first days of a new workspace are always busy.

        return $rows->filter(fn ($r) => isset($names[$r->tenant_id]))->sortByDesc('today')->take(5)->map(fn ($r) => [
            'key' => "heavy:{$r->tenant_id}", 'provider' => null, 'title' => "{$names[$r->tenant_id]} uses much more AI than usual", 'days' => 7, 'link' => "/admin/workspaces/{$r->tenant_id}",
            'text' => number_format($r->today).' credits in the last 24 hours. A usual day has about '.number_format($r->earlier / 28).'. The limit of its plan still holds. Ask the customer if you do not know why.',
        ])->values()->all();
    }

    /** True when every AI provider in use may train on what it receives, and the settings forbid that for customer details. */
    public static function personalBlocked(?Collection $list = null): bool
    {
        $list ??= ServiceProvider::where('kind', 'ai')->where('enabled', true)->get();

        return config('growvia.ai.protect_personal') && $list->isNotEmpty() && $list->every(fn ($p) => $p->config['trains'] ?? false);
    }

    /** Each problem is mailed once, and again after some days when it is still there. */
    public static function mail(): void
    {
        $new = array_values(array_filter(self::problems(), fn ($p) => Cache::add("watch:{$p['key']}", 1, now()->addDays($p['days']))));
        if ($new) {
            $title = count($new) === 1 ? $new[0]['title'] : count($new).' things about your providers';
            Notification::send(Admin::where('active', true)->get(), new PlatformNotice($title, implode("\n", array_map(fn ($p) => $p['provider'] ? $p['text'] : "{$p['title']}. {$p['text']}", $new)), $new[0]['link']));
        }
    }

    /** New details or a fresh start: a new problem is worth a new e-mail. */
    public static function forget(ServiceProvider $p): void
    {
        Cache::forget("watch:fix:{$p->id}");
        Cache::forget("watch:all:{$p->kind}");
    }

    private static function nearly(ServiceProvider $p, array $used): ?string
    {
        return match (true) {
            $p->monthly_budget > 0 && $used['cost'] >= $p->monthly_budget * self::NEARLY => '$'.number_format($used['cost'], 2).' of $'.number_format($p->monthly_budget, 2),
            $p->monthly_limit > 0 && $used['month'] >= $p->monthly_limit * self::NEARLY => number_format($used['month']).' of '.number_format($p->monthly_limit).' requests',
            default => null,
        };
    }
}
