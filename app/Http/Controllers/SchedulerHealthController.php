<?php

namespace App\Http\Controllers;

use App\Support\HealthReport;
use Illuminate\Http\JsonResponse;

/**
 * EA-7 (O-05): is cron running? Only a status and a number of minutes are returned, never configuration. A monitor
 * should treat 503 as a warning: the cron order can be paused on purpose.
 */
class SchedulerHealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $stale = HealthReport::schedulerIsStale();

        return response()->json([
            'status' => $stale ? 'stale' : 'ok',
            'minutes_since_heartbeat' => HealthReport::heartbeatAgeMinutes(),
        ], $stale ? 503 : 200);
    }
}
