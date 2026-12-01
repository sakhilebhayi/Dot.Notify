<?php

use App\Console\Commands\DispatchDueSchedules;
use App\Console\Commands\DispatchQueuedNotifications;
use App\Console\Commands\Heartbeat;
use App\Console\Commands\PruneNotifyData;
use App\Console\Commands\PublishMetrics;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── Scheduled Platform Jobs ──────────────────────────────────────────────────
// This platform's first scheduled process — see
// docs/superpowers/specs/2026-08-09-queued-notification-dispatch-design.md.
// Every minute, not daily: a notification platform needs timely delivery,
// not a periodic health check.
// EA-2 (R-03): the overlap lock expires after 5 minutes, so a run killed by the host cannot stop delivery for a day.
Schedule::command(DispatchQueuedNotifications::class)
    ->everyMinute()
    ->withoutOverlapping(5);

// NotifySchedule's cron_expression is evaluated to-the-minute (see
// NotifySchedule::isDueAt()), so this also has to run every minute, not on
// its own schedule — a schedule due at 09:00 only matches during the 09:00
// minute.
Schedule::command(DispatchDueSchedules::class)
    ->everyMinute()
    ->withoutOverlapping(5);

// EA-2: proof the scheduler runs. /up reads it (EA-7); kept under the essential-only cron order ("heartbeat").
Schedule::command(Heartbeat::class)->everyMinute();

// Daily aggregate snapshot for Dot.Analytics (counts from the delivery log, per company). Queued; sends nothing
// until ANALYTICS_INGEST_URL and ANALYTICS_INGEST_SECRET are set. Needs a queue worker, like delivery does.
Schedule::command(PublishMetrics::class)
    ->dailyAt('03:00')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

// EA-3 (D-01, POPIA s14): remove personal information past its retention period. It sends nothing, so under the
// owner's essential-only cron order (config/dot_cron.php) it is paused until the owner adds it to the essential list
// or lifts the order; `php artisan notify:prune` can be run by hand meanwhile.
Schedule::command(PruneNotifyData::class)
    ->dailyAt('02:30')
    ->timezone('UTC')
    ->withoutOverlapping(60);
