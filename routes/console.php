<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('growvia:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('growvia:tick --sync')->hourlyAt(7)->withoutOverlapping(30);
Schedule::command('queue:prune-failed --hours=720')->daily();
Schedule::call(function () {
    DB::table('webhook_events')->where('created_at', '<', now()->subDays(14))->delete();
    DB::table('sync_runs')->where('created_at', '<', now()->subDays(60))->delete();
    DB::table('provider_events')->where('created_at', '<', now()->subDays(90))->delete();
    DB::table('provider_usage')->where('day', '<', now()->subMonths(13)->toDateString())->delete();
})->dailyAt('03:20')->name('clean-up');
