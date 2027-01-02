<?php

use App\Console\Commands\CreateWaitingAttendanceCommand;
use App\Console\Commands\SendSiteStatusUpdateRemindersCommand;
use App\Console\Commands\UpdateAttendanceStatusCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();


Schedule::command(CreateWaitingAttendanceCommand::class)
    ->everyThreeHours()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-waiting.log'));

// Clean up stale resumable/chunked upload temp files (see ChunkedUploadService)
Schedule::command('chunked-uploads:cleanup')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/chunked-uploads-cleanup.log'));

// Update attendance statuses at the end of the workday (7:00 PM)
// This will mark users as absent if they didn't clock in
Schedule::command(UpdateAttendanceStatusCommand::class)
    ->everyThreeHours()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-status-update.log'));


// Document notification scheduling
Schedule::command('notifications:send-document-notifications')
    ->dailyAt('09:00')
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/document-notifications.log'));

Schedule::command(CreateWaitingAttendanceCommand::class)
    ->everyThreeHours()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-waiting.log'));


Schedule::command('attendance:auto-close-stale-shifts')
    ->everyFiveMinutes()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-auto-close-stale-shifts.log'));

Schedule::command('attendance:auto-close-stale-location')
    ->everyFiveMinutes()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-auto-close-stale-location.log'));


Schedule::command('attendance:mark-missed-clock-ins-absent')
    ->everyFiveMinutes()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-mark-missed-clock-ins-absent.log'));


Schedule::command('attendance:send-silent-notifications')
    ->everyFiveMinutes()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/attendance-silent-notifications.log'));


// Send FCM push reminders to assigned users when a project notification's
// last site status update is older than 30 days. Repeats until completed.
Schedule::command(SendSiteStatusUpdateRemindersCommand::class)
    ->everyFiveMinutes()
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/project-notification-site-status-reminders.log'));

// Generate the new year's recurring holidays before daily holiday attendance.
Schedule::command(\App\Console\Commands\GenerateAnnualPublicHolidaysCommand::class)
    ->yearlyOn(1, 1, '00:01')
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/public-holidays-annual.log'));

// Truncate the api_request_logs table every 3 days to keep its size under control.
Schedule::command('forum:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/forum-dispatch-due.log'));

Schedule::call(fn () => DB::table('api_access_refusals')->where('day', '<', now()->subDays(30)->toDateString())->delete())
    ->name('api-access-refusals:prune')
    ->daily();

Schedule::command('api-request-logs:truncate')
    ->cron('0 0 */3 * *')
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/api-request-logs-truncate.log'));

// Keep slow_requests / slow_queries to PERF_RETENTION_DAYS (default 14).
Schedule::command('model:prune', [
    '--model' => [\App\Models\SlowRequest::class, \App\Models\SlowQuery::class],
])
    ->dailyAt('03:30')
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/performance-prune.log'));
