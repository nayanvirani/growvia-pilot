<?php

namespace App\Platform;

use App\Guard\Rules;
use App\Models\ChannelAccount;
use App\Models\PlatformRule;
use App\Models\Store;
use App\Stores\Markets;

/** What each connection can really do, in five steps from “public pages” to “small things alone”. */
class Levels
{
    /** Channels the app can change after approval, and the kind of work it is. The others are only read. */
    private const CHANGES = ['meta' => 'posts', 'linkedin' => 'posts', 'pinterest' => 'posts', 'youtube' => 'posts', 'google' => 'ads', 'hubspot' => 'crm', 'mailchimp' => 'emails', 'klaviyo' => 'emails', 'mailbox' => 'messages'];

    public function __construct(private Rules $rules) {}

    /** @return list<array{name: string, level: string, read_at: ?string, state: string, link: string}> */
    public function show(): array
    {
        $list = [];
        foreach (Store::where('status', '!=', 'disconnected')->whereNotIn('platform', ['web', 'csv'])->orderBy('name')->get() as $s) {
            $can = Markets::can($s->platform, $s->mode === 'live');
            $alone = ($can['texts'] === 'approval' && $this->rules->may('listings') === 'do') || ($can['prices'] === 'approval' && $this->rules->may('prices') === 'do');
            $list[] = ['key' => $s->platform, 'name' => $s->name, 'level' => self::level(in_array('approval', $can, true), $can['texts'] === 'file' && $s->mode === 'live', $alone), 'read_at' => $s->last_synced_at, 'state' => $s->status, 'file' => $s->mode !== 'live',
                'link' => $s->mode === 'live' ? "/connect/{$s->platform}" : "/connect/report/{$s->platform}"];
        }
        foreach (ChannelAccount::where('status', '!=', 'disconnected')->orderBy('name')->get(['id', 'provider', 'name', 'status', 'synced_at', 'created_at']) as $c) {
            $work = self::CHANGES[$c->provider] ?? null;
            $changes = $work && ($c->provider !== 'google' || config('growvia.google.ads'));
            $list[] = ['key' => $c->provider, 'name' => str_contains(mb_strtolower($c->name), mb_strtolower($n = Providers::name($c->provider))) ? $c->name : "{$n}, {$c->name}", 'level' => self::level($changes, false, $changes && $this->rules->may($work) === 'do'), 'read_at' => $c->synced_at, 'state' => $c->status, 'file' => false, 'link' => "/connect/{$c->provider}"];
        }

        return $list;
    }

    private static function level(bool $changes, bool $prepares, bool $alone): string
    {
        return match (true) {
            $changes && $alone => 'C4', $changes => 'C3', $prepares => 'C2', default => 'C1'
        };
    }

    /** The rules of the platforms this workspace uses. @return list<array> */
    public static function rules(array $keys): array
    {
        return PlatformRule::whereIn('platform', $keys)->orderBy('platform')->orderBy('id')->get()->map(fn ($r) => $r->only(['id', 'text', 'source']) + ['checked_on' => $r->checked_on->toDateString(), 'name' => Markets::name($r->platform), 'old' => $r->checked_on->lt(now()->subDays(180))])->all();
    }
}
