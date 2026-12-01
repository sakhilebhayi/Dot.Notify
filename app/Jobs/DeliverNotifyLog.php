<?php

namespace App\Jobs;

use App\Models\NotifyLog;
use App\Services\NotifyDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers one NotifyLog. Requires a running queue worker
 * (php artisan queue:work); the every-minute sweeper only enqueues these.
 *
 * Unique per log id until a worker starts it, so the sweeper and the ingest
 * endpoint cannot pile duplicates onto the queue. That is only an
 * optimisation: correctness comes from the row claim inside
 * NotifyDispatcher::dispatch(), which makes a duplicate job a no-op.
 *
 * Transient failures are rescheduled here with the log's own backoff
 * (30s, 2m, 8m, 32m), up to 5 attempts total. $tries / backoff() only
 * govern unexpected crashes of the job itself.
 */
class DeliverNotifyLog implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $logId) {}

    public function uniqueId(): string
    {
        return (string) $this->logId;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return NotifyDispatcher::BACKOFF;
    }

    public function handle(NotifyDispatcher $dispatcher): void
    {
        $log = NotifyLog::withoutGlobalScopes()->find($this->logId);

        if (! $log) {
            return;
        }

        $attempts = (int) $log->attempts;

        $dispatcher->dispatch($log);

        $log->refresh();

        // Re-queue only after a real attempt that asked for a retry. A log this run did not claim (not yet due, or
        // another worker has it) is left to its own job and the sweeper, never re-dispatched in a loop.
        if ($log->status === 'retrying' && (int) $log->attempts > $attempts) {
            static::dispatch($this->logId)->delay(NotifyDispatcher::backoffSeconds($log->attempts));
        }
    }
}
