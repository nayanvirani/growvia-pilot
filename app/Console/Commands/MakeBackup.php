<?php

namespace App\Console\Commands;

use App\Platform\Backup;
use App\Support\UserError;
use Illuminate\Console\Command;

class MakeBackup extends Command
{
    protected $signature = 'growvia:backup {--check : Load the newest copy into a temporary database and compare it}';

    protected $description = 'Copy the database and pictures to storage/app/backups, or test the newest copy';

    public function handle(Backup $backup): int
    {
        try {
            if ($this->option('check')) {
                $this->info($backup->check());
            } else {
                $done = $backup->run();
                $this->info("Saved {$done['file']} (".round($done['size'] / 1024).' KB)');
            }
        } catch (UserError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
