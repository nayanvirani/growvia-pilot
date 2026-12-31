<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** What has to be right before real customers use this server. */
class LiveCheck
{
    private const SPARE = 2 * 1024 ** 3;

    public static function alive(string $queue): bool
    {
        return config('queue.default') === 'sync' || (int) Cache::get("worker:{$queue}", 0) > now()->subMinutes(5)->getTimestamp();
    }

    /** @return list<array{title: string, ok: bool, text: string}> */
    public function results(): array
    {
        $backup = Backup::status();
        $recent = isset($backup['at']) && Carbon::parse($backup['at'])->gt(now()->subHours(26));
        $free = (int) @disk_free_space(storage_path());
        $secure = str_starts_with((string) config('app.url'), 'https://');
        $row = fn (string $title, bool $ok, string $good, string $bad) => ['title' => $title, 'ok' => $ok, 'text' => $ok ? $good : $bad];

        return [
            $row('Live mode', app()->isProduction(), 'On', 'Set APP_ENV=production in .env'),
            $row('Error details are hidden', ! config('app.debug'), 'Visitors see no technical details', 'Set APP_DEBUG=false in .env. Error pages can show passwords'),
            $row('HTTPS address', $secure, (string) config('app.url'), 'Install a certificate, then set APP_URL=https://... in .env'),
            $row('Sign-in cookies need HTTPS', (bool) config('session.secure'), 'On', $secure ? 'Remove SESSION_SECURE_COOKIE from .env' : 'Switches on by itself with an HTTPS address'),
            $row('Background jobs', self::alive('main') && self::alive('agent'), 'Both workers are running', 'Run bash deploy/setup-workers.sh once'),
            $row('Backup of the last day', $recent && empty($backup['failed_at']) && empty($backup['check_error']), 'Made and readable', 'See Settings, Backups'),
            $row('Free disk space', $free > self::SPARE, round($free / 1024 ** 3).' GB free', 'Less than 2 GB free. Backups and pictures may fail'),
            $row('No sample accounts', ! Admin::where('email', 'like', '%@growvia-pilot.test')->exists() && ! User::where('email', 'like', '%@growvia-pilot.test')->exists(), 'None found', 'Remove the sample accounts. Their passwords are public in the README'),
        ];
    }
}
