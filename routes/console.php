<?php

use App\Jobs\RefreshDailyStats;
use App\Models\Platform\DatabaseNotification;
use App\Services\Ops\Import\ImportStaging;
use App\Services\PatientPortalService;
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

// Direct-to-S3 uploads that were never completed, and API tokens past their expiry.
Schedule::command('lab:storage:prune-pending')->dailyAt('03:30');
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('03:45');

// Partitioned history tables (audit_logs, stock_movements): create next year's partitions long before they are needed, and report db health daily.
Schedule::command('lab:partitions:maintain')->weeklyOn(1, '01:15')->withoutOverlapping()->onOneServer();
Schedule::command('lab:db:health')->dailyAt('06:30')->onOneServer();

// Overdue invoices, long-open shifts, low stock / expiring batches (see lab:notify-reminders).
Schedule::command('lab:notify-reminders')->dailyAt('07:00');

// Appointments: reminders (24 h / 2 h before) and automatic no-show marking.
Schedule::command('appointments:send-reminders')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('appointments:mark-no-shows')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

// Import wizard: uploaded files nobody confirmed are removed after a day.
Schedule::call(fn () => app(ImportStaging::class)->prune(24))->dailyAt('03:50')->name('import-staging-prune');

// Portal: printed temporary passwords are destroyed once they expire (addendum 19).
Schedule::call(fn () => app(PatientPortalService::class)->purgeExpiredTemporaryPasswords())->hourly()->name('portal-purge-temp-passwords');

// Backups (off until BACKUP_ENABLED=true and a BACKUP_PASSPHRASE is set; a run without a passphrase fails loudly and notifies the Owner).
if (config('backup.enabled')) {
    Schedule::command('lab:backup', ['--source' => 'schedule'])->dailyAt((string) config('backup.time'))->withoutOverlapping(180)->onOneServer()->name('lab-backup');

    // lab:upgrade only trusts a backup that was restored successfully, so prove one every week.
    if (config('backup.verify_weekly')) {
        Schedule::command('lab:backup:verify')->weeklyOn(0, '04:30')->withoutOverlapping(180)->onOneServer()->name('lab-backup-verify');
    }
}
