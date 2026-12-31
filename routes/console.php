<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('growvia:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('growvia:tick --sync')->hourlyAt(7)->withoutOverlapping(30);
Schedule::command('queue:prune-failed --hours=720')->daily();
Schedule::command('growvia:clean')->dailyAt('03:20')->withoutOverlapping(120);
Schedule::command('growvia:backup')->dailyAt('02:30')->withoutOverlapping(120)->when(fn () => config('growvia.backup.enabled'));
Schedule::command('growvia:backup --check')->weeklyOn(0, '04:30')->withoutOverlapping(120)->when(fn () => config('growvia.backup.enabled'));
