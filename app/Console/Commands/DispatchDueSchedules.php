<?php

namespace App\Console\Commands;

use App\Jobs\DeliverNotifyLog;
use App\Models\NotifyLog;
use App\Models\NotifySchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The other half of the notify_schedules gap (see App\Models\NotifySchedule's
 * own doc comment): this is what actually decides "due" and turns it into
 * real NotifyLog rows, the same queued-status entry point every other send
 * path in this app produces (see WebhookInboundController, this platform's
 * proven precedent for creating a NotifyLog outside a direct user action).
 *
 * A schedule fires on a timer, not a domain event, so it has no triggering
 * payload to pull a recipient from — recipients is the schedule's own
 * explicit list.
 */
class DispatchDueSchedules extends Command
{
    protected $signature = 'notify:dispatch-schedules';

    protected $description = 'Create queued NotifyLog rows for every NotifySchedule due this minute.';

    public function handle(): int
    {
        $now = now();
        $dispatchedSchedules = 0;
        $createdLogs = 0;
        $logIds = [];

        // EA-2 (P-03, R-05): only schedules that are due are read (next_run_at has passed, or was never set), and a
        // minute missed while cron was down is caught up once within the hour instead of being lost.
        NotifySchedule::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', $now))
            ->whereHas('rule', fn ($query) => $query->where('is_active', true))
            ->with('rule.template', 'rule.channel')
            ->get()
            ->each(function (NotifySchedule $schedule) use ($now, &$dispatchedSchedules, &$createdLogs, &$logIds) {
                if ($schedule->alreadyRanThisMinute($now)) {
                    return;
                }

                $due = $schedule->next_run_at !== null
                    ? $schedule->next_run_at->greaterThanOrEqualTo($now->copy()->subHour())
                    : $schedule->isDueAt($now);

                // A run that is not due (or was missed by more than an hour) only moves on to the next run time.
                if (! $due) {
                    $schedule->update(['next_run_at' => $schedule->nextRunAfter($now)]);

                    return;
                }

                $rule = $schedule->rule;
                $template = $rule->template;

                // A schedule carries no event data: every slot renders empty and a line left blank is dropped,
                // never a literal "{{ owner }}" in someone's inbox.
                preg_match_all('/\{\{ (.+?) \}\}/', (string) $template?->subject.' '.(string) $template?->body, $slots);
                $blank = array_fill_keys($slots[1], '');

                // One transaction per schedule: every recipient's log and the schedule's new run time commit
                // together, so a crash part-way leaves the schedule due again rather than half sent.
                $ids = DB::transaction(function () use ($schedule, $rule, $template, $now, $blank) {
                    $ids = [];

                    foreach ($schedule->recipients ?? [] as $recipient) {
                        // EA-2 (Q-02): carried like every other log, so rate ceilings, opt-outs and analytics see it.
                        $ids[] = NotifyLog::create([
                            'team_id' => $schedule->team_id,
                            'channel_id' => $rule->channel_id,
                            'template_id' => $rule->template_id,
                            'rule_id' => $rule->id,
                            'event' => $rule->trigger_event,
                            'notification_type' => 'transactional',
                            'recipient' => $recipient,
                            'subject' => $template?->renderSubject($blank) ?: null,
                            'body_preview' => $template?->render($blank, true),
                            'status' => 'queued',
                        ])->id;
                    }

                    $schedule->update(['last_run_at' => $now, 'next_run_at' => $schedule->nextRunAfter($now)]);

                    return $ids;
                });

                $createdLogs += count($ids);
                $logIds = array_merge($logIds, $ids);
                $dispatchedSchedules++;
            });

        // EA-2 (R-06): delivered at once, not a minute later by the sweeper (which still catches any that fail to enqueue).
        foreach ($logIds as $id) {
            try {
                DeliverNotifyLog::dispatch($id);
            } catch (Throwable) {
                // The sweeper enqueues it.
            }
        }

        $this->info("Schedule dispatch complete: {$dispatchedSchedules} schedule(s) ran, {$createdLogs} notification(s) queued.");

        return self::SUCCESS;
    }
}
