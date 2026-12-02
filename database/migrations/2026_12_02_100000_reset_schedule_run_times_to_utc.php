<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EA-8 (F-01): next_run_at used to be saved as the schedule's own wall-clock time and read back as UTC, so a 09:00
 * Africa/Johannesburg schedule fired at 11:00. It is now saved in UTC. Rows saved the old way are cleared; the
 * dispatcher works the next run out again from the schedule's time zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notify_schedules')
            ->whereNotNull('timezone')
            ->whereNotIn('timezone', ['UTC', 'Etc/UTC', ''])
            ->update(['next_run_at' => null]);
    }

    public function down(): void
    {
        // Nothing to restore: the cleared value is recomputed on the next run.
    }
};
