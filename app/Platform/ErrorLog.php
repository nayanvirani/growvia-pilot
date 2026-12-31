<?php

namespace App\Platform;

use App\Models\AppError;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/** Collects errors of the app for the super admin. The log file still gets every one of them in full. */
class ErrorLog
{
    /** A flood of different errors must not fill the database. */
    private const MOST = 1000;

    public static function record(Throwable $e): void
    {
        // Database errors carry the values of the query. Only what the database itself said is kept.
        $text = $e instanceof QueryException ? ($e->getPrevious()?->getMessage() ?? 'Database error') : $e->getMessage();
        $frames = array_values(array_filter([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()], fn ($f) => isset($f['file'], $f['line']) && ! str_contains($f['file'], '/vendor/')));
        $lines = array_map(fn ($f) => Str::after($f['file'], base_path().'/').':'.$f['line'], $frames);
        $place = $lines[0] ?? basename($e->getFile()).':'.$e->getLine();
        $route = request()->route();
        $worker = array_any($_SERVER['argv'] ?? [], fn ($a) => is_string($a) && str_starts_with($a, 'queue:'));

        self::save($route ? 'web' : ($worker ? 'job' : 'command'), $e::class, $text, $place, $route ? request()->method().' /'.ltrim($route->uri(), '/') : null, implode("\n", array_slice($lines, 0, 12)), $e::class.$place);
    }

    /** A page that could not be drawn in somebody's browser. */
    public static function browser(string $message, string $page): void
    {
        $page = preg_replace('#/\d+(?=/|$)#', '/{id}', strtok($page, '?') ?: '/');
        self::save('browser', 'Page could not be shown', $message, null, $page, null, $page.$message);
    }

    private static function save(string $kind, string $type, string $message, ?string $place, ?string $page, ?string $trace, string $same): void
    {
        try {
            $hash = sha1("{$kind}:{$same}");
            $now = ['last_at' => now(), 'solved_at' => null, 'message' => self::clean($message), 'page' => $page ? Str::limit($page, 240) : null, 'tenant_id' => rescue(fn () => app(TenantContext::class)->id(), null, false)];
            if (AppError::where('hash', $hash)->increment('times', 1, $now) || AppError::count() >= self::MOST) {
                return;
            }
            AppError::insertOrIgnore($now + ['hash' => $hash, 'kind' => $kind, 'type' => Str::limit($type, 180), 'place' => $place ? Str::limit($place, 240) : null, 'trace' => $trace, 'first_at' => now()]);
        } catch (Throwable) {
            // Without a database there is still the log file.
        }
    }

    /** Leaves out what could belong to a person or open an account. */
    public static function clean(string $text): string
    {
        $text = preg_replace(['/DETAIL:.*/s', '/\b(entry|value:?) \'.*?\'(?= for |$)/i', '/: "[^"]*"/', '#(https?://[^\s?"\']+)\?[^\s"\']*#', '/[^\s"\'<>(),;:=]+@[^\s"\'<>(),;:=]+/', '/(?<![\w-])(?=[\w-]*\d)(?=[\w-]*[a-z])[\w-]{24,}/i'],
            ['', '$1 (hidden)', ': (hidden)', '$1', '(e-mail)', '(hidden)'], mb_scrub($text)) ?? 'Unreadable message';

        return Str::limit(trim(preg_replace('/\s+/u', ' ', $text)), 480);
    }
}
