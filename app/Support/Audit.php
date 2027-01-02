<?php

namespace App\Support;

use App\Jobs\SendPush;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\User;

class Audit
{
    /** Shown instead of a person when the agent or a super admin did it. */
    public static ?string $actor = null;

    /** Null for jobs and for super admins, who are not workspace users. */
    public static function userId(): ?int
    {
        return auth()->user() instanceof User ? auth()->id() : null;
    }

    public static function log(string $action, ?string $target = null, array $metadata = []): void
    {
        AuditLog::create(['actor_id' => self::$actor ? null : self::userId(), 'actor_name' => self::$actor, 'action' => $action, 'target' => $target ? mb_substr($target, 0, 250) : null, 'metadata' => $metadata ?: null]);
    }

    public static function alert(string $message, string $level = 'info', ?string $link = null): void
    {
        Alert::create(['message' => mb_substr($message, 0, 250), 'level' => $level, 'link' => $link]);
        SendPush::about($level === 'info' ? 'small' : 'problems', $message, $link);
    }

    /** Runs work whose log entries are signed with the given name. */
    public static function as(string $actor, callable $work): mixed
    {
        [$before, self::$actor] = [self::$actor, $actor];
        try {
            return $work();
        } finally {
            self::$actor = $before;
        }
    }
}
