<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * EA-2: records that the scheduler ran this minute (cache key notify:heartbeat, a unix time). Nothing else.
 * The health check reads it to tell a stopped cron apart from a quiet day.
 */
class Heartbeat extends Command
{
    public const KEY = 'notify:heartbeat';

    protected $signature = 'notify:heartbeat';

    protected $description = 'Record that the scheduler ran (read by the health check).';

    public function handle(): int
    {
        Cache::forever(self::KEY, now()->timestamp);

        return self::SUCCESS;
    }
}
