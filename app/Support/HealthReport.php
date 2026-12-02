<?php

namespace App\Support;

use App\Console\Commands\Heartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-7 (O-05): what "healthy" means beyond "PHP booted". /up answers from the database and the queue (a person is
 * waiting for these); /up/scheduler answers from the cron heartbeat, which is a warning, not an outage, because the
 * cron order can be paused on purpose (essential-only).
 */
final class HealthReport
{
    /** Minutes a queued job may wait before the worker is treated as stopped. */
    public const QUEUE_STUCK_MINUTES = 30;

    /** Minutes without a heartbeat before the scheduler is treated as stopped. */
    public const HEARTBEAT_STALE_MINUTES = 10;

    /**
     * Whole minutes the oldest waiting job has waited, or null when nothing waits (or the queue is not the database).
     */
    public static function oldestQueuedJobMinutes(): ?int
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable((string) config('queue.connections.database.table', 'jobs'))) {
            return null;
        }

        $oldest = DB::table((string) config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', now()->timestamp)
            ->min('available_at');

        return $oldest === null ? null : (int) floor((now()->timestamp - (int) $oldest) / 60);
    }

    public static function queueIsStuck(): bool
    {
        $minutes = self::oldestQueuedJobMinutes();

        return $minutes !== null && $minutes >= self::QUEUE_STUCK_MINUTES;
    }

    /** Whole minutes since the scheduler last ran, or null when it never has (or the cache is empty). */
    public static function heartbeatAgeMinutes(): ?int
    {
        $at = Cache::get(Heartbeat::KEY);

        return is_numeric($at) ? (int) floor((now()->timestamp - (int) $at) / 60) : null;
    }

    public static function schedulerIsStale(): bool
    {
        $age = self::heartbeatAgeMinutes();

        return $age === null || $age >= self::HEARTBEAT_STALE_MINUTES;
    }
}
