<?php

namespace App\Console\Commands;

use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * EA-3 (D-01, POPIA s14): personal information is not kept longer than needed.
 *
 *   delivery log (recipient, subject, message)       notify.retention.log_days     (default 90)
 *   what platforms and webhooks sent                 notify.retention.payload_days (default 30)
 *   in-app notifications, once read                  notify.retention.notification_days (default 90)
 *   failed queue jobs (they carry payloads)          notify.retention.failed_job_days (default 30)
 *
 * Rows still in flight (queued, sending, retrying) are never removed. Deletes in small batches so the SQLite
 * write lock is held only briefly. --dry-run counts without deleting.
 */
class PruneNotifyData extends Command
{
    protected $signature = 'notify:prune {--dry-run : Count what would be removed, remove nothing}';

    protected $description = 'Remove delivery logs, payloads, read notifications and failed jobs past their retention period.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $days = fn (string $key, int $default) => max(1, (int) config("notify.retention.{$key}", $default));

        $counts = [
            'delivery log rows' => $this->prune(
                NotifyLog::withoutGlobalScopes()->whereNotIn('status', ['queued', 'sending', 'retrying'])->where('created_at', '<', now()->subDays($days('log_days', 90))),
                $dry,
            ),
            'inbound events' => $this->prune(
                NotifyInboundEvent::withoutGlobalScopes()->where('created_at', '<', now()->subDays($days('payload_days', 30))),
                $dry,
            ),
            'read notifications' => $this->prune(
                DB::table('notifications')->whereNotNull('read_at')->where('created_at', '<', now()->subDays($days('notification_days', 90))),
                $dry,
            ),
            'failed jobs' => $this->prune(
                DB::table('failed_jobs')->where('failed_at', '<', now()->subDays($days('failed_job_days', 30))),
                $dry,
            ),
        ];

        foreach ($counts as $what => $count) {
            $this->line(($dry ? 'Would remove ' : 'Removed ')."{$count} {$what}.");
        }

        return self::SUCCESS;
    }

    /** @param  Builder<Model>|\Illuminate\Database\Query\Builder  $query */
    private function prune($query, bool $dry): int
    {
        if ($dry) {
            return (clone $query)->count();
        }

        $removed = 0;

        do {
            $ids = (clone $query)->limit(500)->pluck('id');
            $table = $query instanceof Builder ? $query->getModel()->getTable() : $query->from;
            $batch = $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids->all())->delete();
            $removed += $batch;
        } while ($batch > 0);

        return $removed;
    }
}
