<?php

namespace App\Platform;

use App\Support\UserError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Nightly copies of the database and the stored pictures, and a restore test that proves a copy can be read back.
 * APP_KEY is left out on purpose: whoever holds a copy without the key cannot read the saved provider keys.
 */
class Backup
{
    private const COUNTED = ['migrations', 'tenants', 'users', 'payments', 'products'];

    public static function folder(): string
    {
        return storage_path('app/backups');
    }

    /** @return array<string, mixed> What happened last, for the super admin. */
    public static function status(): array
    {
        return json_decode((string) @file_get_contents(self::folder().'/status.json'), true) ?: [];
    }

    /** @return array{file: string, size: int} */
    public function run(): array
    {
        File::ensureDirectoryExists(self::folder(), 0750);
        try {
            $file = $this->copy();
        } catch (\Throwable $e) {
            $this->note(['failed_at' => now()->toIso8601String(), 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->note(['at' => now()->toIso8601String(), 'file' => basename($file), 'size' => filesize($file), 'failed_at' => null, 'error' => null]);
        $this->prune();

        return ['file' => $file, 'size' => filesize($file)];
    }

    /** Loads the newest copy into a database of its own, compares it and removes that database again. */
    public function check(): string
    {
        $file = collect(glob(self::folder().'/*.sql.gz'))->sort()->last() ?? throw new UserError('There is no backup yet.');
        try {
            $message = $this->restore($file);
            $this->note(['checked_at' => now()->toIso8601String(), 'checked_file' => basename($file), 'check_error' => null]);

            return $message;
        } catch (\Throwable $e) {
            $this->note(['checked_at' => now()->toIso8601String(), 'checked_file' => basename($file), 'check_error' => $e->getMessage()]);
            throw $e;
        }
    }

    private function copy(): string
    {
        $db = $this->database();
        $base = self::folder().'/'.now()->format('Y-m-d_His');
        $counts = $this->counts(DB::connection());
        $dump = $db['driver'] === 'pgsql'
            ? ['pg_dump', '--no-owner', '--no-privileges', ...$this->login($db), $db['database']]
            : ['mysqldump', '--single-transaction', '--quick', '--no-tablespaces', ...$this->gtid(), ...$this->login($db), $db['database']];
        $this->shell('umask 027; "$@" | gzip > "$OUT.part" && mv "$OUT.part" "$OUT"', $dump, $db, ['OUT' => "{$base}.sql.gz"]);
        file_put_contents("{$base}.json", json_encode($counts));
        if (is_dir(storage_path('app/private/media'))) {
            $this->shell('umask 027; "$@"', ['tar', '-czf', "{$base}.media.tar.gz", '-C', storage_path('app/private'), 'media'], $db);
        }

        return "{$base}.sql.gz";
    }

    private function restore(string $file): string
    {
        $db = $this->database();
        $name = "{$db['database']}_restore_check";
        $quote = fn (string $n) => $db['driver'] === 'pgsql' ? '"'.str_replace('"', '""', $n).'"' : '`'.str_replace('`', '``', $n).'`';
        DB::statement('DROP DATABASE IF EXISTS '.$quote($name));
        DB::statement('CREATE DATABASE '.$quote($name));
        try {
            $load = $db['driver'] === 'pgsql' ? ['psql', '-q', '-v', 'ON_ERROR_STOP=1', ...$this->login($db), $name] : ['mysql', ...$this->login($db), $name];
            $this->shell('gzip -dc "$IN" | "$@" > /dev/null', $load, $db, ['IN' => $file]);
            config(['database.connections.restore_check' => ['database' => $name, 'url' => null] + $db]);
            $found = $this->counts(DB::connection('restore_check'));
        } finally {
            DB::purge('restore_check');
            DB::statement('DROP DATABASE IF EXISTS '.$quote($name));
        }
        // Rows saved while the copy was made can only add to these numbers.
        foreach (json_decode((string) @file_get_contents(substr($file, 0, -7).'.json'), true) ?: [] as $table => $rows) {
            if (($found[$table] ?? 0) < $rows) {
                throw new UserError("The copy has {$found[$table]} rows in {$table}, but {$rows} were expected.");
            }
        }

        return basename($file).' can be restored: '.collect($found)->map(fn ($n, $t) => "{$n} {$t}")->implode(', ').'.';
    }

    /** @return array<string, int> */
    private function counts($connection): array
    {
        return array_combine(self::COUNTED, array_map(fn ($t) => $connection->table($t)->count(), self::COUNTED));
    }

    private function database(): array
    {
        $db = DB::connection()->getConfig();

        return in_array($db['driver'], ['mysql', 'mariadb', 'pgsql'], true) ? $db : throw new UserError('Backups work with MySQL and PostgreSQL.');
    }

    private function login(array $db): array
    {
        if ($db['driver'] !== 'pgsql' && ! empty($db['unix_socket'])) {
            return ["--socket={$db['unix_socket']}", "--user={$db['username']}"];
        }

        return ["--host={$db['host']}", "--port={$db['port']}", $db['driver'] === 'pgsql' ? "--username={$db['username']}" : "--user={$db['username']}"];
    }

    /** Only the original MySQL client knows this option. MariaDB's stops at it. */
    private function gtid(): array
    {
        return str_contains(Process::run(['mysqldump', '--version'])->output(), 'MariaDB') ? [] : ['--set-gtid-purged=OFF'];
    }

    /** The password travels in the environment, so it never shows in the list of running programs. */
    private function shell(string $script, array $arguments, array $db, array $env = []): void
    {
        $result = Process::timeout(3000)->env($env + ['MYSQL_PWD' => (string) $db['password'], 'PGPASSWORD' => (string) $db['password']])->run(['bash', '-c', "set -eo pipefail; {$script}", 'backup', ...$arguments]);
        if (! $result->successful()) {
            foreach (glob(self::folder().'/*.part') as $unfinished) {
                unlink($unfinished);
            }
            throw new UserError(mb_substr(trim($result->errorOutput()) ?: 'The backup program stopped.', 0, 400));
        }
    }

    private function prune(): void
    {
        $keep = max(1, (int) config('growvia.backup.keep'));
        foreach (collect(glob(self::folder().'/*.sql.gz'))->sort()->slice(0, -$keep) as $old) {
            foreach (['.sql.gz', '.json', '.media.tar.gz'] as $part) {
                File::delete(substr($old, 0, -7).$part);
            }
        }
    }

    private function note(array $change): void
    {
        file_put_contents(self::folder().'/status.json', json_encode($change + self::status(), JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
