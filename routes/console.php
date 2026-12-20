<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule backup cleanup tasks
Schedule::command('backups:cleanup-temp')->daily();
Schedule::command('backups:cleanup-logs')->daily();
Schedule::command('backups:cleanup')->daily()->at('03:00');

// Run scheduled backups every minute
Schedule::command('backups:run-scheduled')->everyMinute();

// Pairs have their own schedules and their own cleanup
Schedule::command('pairs:run-scheduled')->everyMinute();
Schedule::command('pairs:cleanup')->daily()->at('03:30');
