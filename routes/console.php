<?php

use App\Jobs\RefreshDailyStats;
use App\Models\Platform\DatabaseNotification;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dashboard read model: today + yesterday every 10 minutes, the last week every night (catches late edits and amendments).
Schedule::job(new RefreshDailyStats(days: 1))->everyTenMinutes()->withoutOverlapping()->name('refresh-daily-stats');
Schedule::job(new RefreshDailyStats(days: 7))->dailyAt('02:30')->withoutOverlapping()->name('refresh-daily-stats-week');

// Read notifications older than LAB_NOTIFICATION_RETENTION_DAYS are removed.
Schedule::command('model:prune', ['--model' => [DatabaseNotification::class]])->dailyAt('03:15');
