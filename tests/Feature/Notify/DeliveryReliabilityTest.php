<?php

namespace Tests\Feature\Notify;

use App\Console\Commands\Heartbeat;
use App\Jobs\DeliverNotifyLog;
use App\Models\NotifyChannel;
use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifySchedule;
use App\Models\NotifyTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\Notify\EventEnabler;
use App\Services\NotifyDispatcher;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * EA-2: delivery reliability (R-01..R-06, E-02, Q-02) and the essential cron list.
 */
class DeliveryReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '77777777-7777-4777-8777-777777777777';

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        config(['notify.ingest.secrets' => ['sheet' => 'sheet-secret', 'projects' => 'projects-secret', 'finance' => 'finance-secret'], 'notify.ingest.rate_limit_per_minute' => 1000]);

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = $this->owner->currentTeam;
        DB::table('teams')->where('id', $this->team->id)->update(['infodot_team_uuid' => self::COMPANY]);
        $this->team = $this->team->fresh();
        NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Mail']);
    }

    private function send(string $platform, array $override = []): TestResponse
    {
        $body = array_replace_recursive([
            'platform' => $platform,
            'company_uuid' => self::COMPANY,
            'event' => 'sheet.mention',
            'recipient' => ['email' => $this->owner->email],
            'data' => ['business_name' => 'Acme', 'workbook_name' => 'Budget', 'title' => 'You were mentioned in a comment', 'url' => 'https://sheet.infodot.app/s/4', 'comment' => 'private words'],
            'idempotency_key' => (string) Str::uuid(),
        ], $override);
        $raw = json_encode($body);
        $ts = now()->timestamp;

        return $this->call('POST', '/api/ingest/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => $ts,
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, $platform.'-secret'),
        ], $raw);
    }

    public function test_a_sheet_notice_is_delivered_through_the_family_rule_with_only_catalogued_data(): void
    {
        app(EventEnabler::class)->enable($this->team, 'sheet', 'sheet.*');

        $this->send('sheet')->assertStatus(202)->assertJsonPath('status', 'routed');

        $log = NotifyLog::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('You were mentioned in a comment', $log->subject);
        $this->assertStringContainsString('Workbook: Budget', $log->body_preview);
        $this->assertStringNotContainsString('private words', $log->body_preview);
        $this->assertSame('sheet.mention', $log->event);
        $this->assertStringNotContainsString('private words', json_encode(NotifyInboundEvent::withoutGlobalScopes()->first()->payload));
    }

    public function test_a_projects_notice_reaches_only_members_of_the_company(): void
    {
        app(EventEnabler::class)->enable($this->team, 'projects', 'projects.*');
        $data = ['data' => ['business_name' => 'Acme', 'project_name' => 'Launch', 'title' => 'A change waits for your approval', 'url' => 'https://projects.infodot.app/p/9']];

        $this->send('projects', ['event' => 'projects.change_submitted'] + $data)->assertStatus(202)->assertJsonPath('status', 'routed');
        $this->send('projects', ['event' => 'projects.change_submitted', 'recipient' => ['email' => 'outsider@elsewhere.test']] + $data)
            ->assertStatus(422)->assertJsonPath('error', 'recipient_not_member');
    }

    public function test_a_rule_for_the_exact_event_wins_over_the_family_rule(): void
    {
        app(EventEnabler::class)->enable($this->team, 'sheet', 'sheet.*');
        $own = NotifyTemplate::create(['team_id' => $this->team->id, 'name' => 'Mention only', 'subject' => 'Mention: {{ title }}', 'body' => '{{ title }}']);
        NotifyRule::create(['team_id' => $this->team->id, 'template_id' => $own->id, 'channel_id' => NotifyChannel::withoutGlobalScopes()->value('id'), 'trigger_event' => 'sheet.mention']);

        $this->send('sheet')->assertStatus(202);

        $this->assertSame('Mention: You were mentioned in a comment', NotifyLog::withoutGlobalScopes()->firstOrFail()->subject);
    }

    public function test_when_routing_fails_nothing_is_kept_and_the_platforms_retry_is_delivered(): void
    {
        app(EventEnabler::class)->enable($this->team, 'sheet', 'sheet.*');
        $key = 'retry-me';
        $fail = true;
        NotifyLog::creating(function () use (&$fail) {
            if ($fail) {
                throw new RuntimeException('database went away');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->send('sheet', ['idempotency_key' => $key]);
            $this->fail('Routing should have thrown.');
        } catch (RuntimeException) {
            // The caller sees a 5xx.
        }
        $this->assertSame(0, NotifyInboundEvent::withoutGlobalScopes()->count(), 'no half-routed event is kept');

        $fail = false;
        $this->send('sheet', ['idempotency_key' => $key])->assertStatus(202)->assertJsonPath('status', 'routed');
        $this->assertSame(1, NotifyLog::withoutGlobalScopes()->count());
    }

    public function test_a_caller_cannot_make_its_own_event_unstoppable_by_calling_it_security(): void
    {
        $template = NotifyTemplate::create(['team_id' => $this->team->id, 'name' => 'Alert', 'subject' => 'Alert', 'body' => 'Alert']);
        NotifyRule::create(['team_id' => $this->team->id, 'template_id' => $template->id, 'channel_id' => NotifyChannel::withoutGlobalScopes()->value('id'), 'trigger_event' => 'invoice.alert']);

        $this->send('finance', ['event' => 'invoice.alert', 'notification_type' => 'security', 'data' => []])->assertStatus(202);

        $this->assertSame('transactional', NotifyLog::withoutGlobalScopes()->firstOrFail()->notification_type);
    }

    private function emailLog(string $recipient = 'nobody@example.test'): NotifyLog
    {
        return NotifyLog::withoutGlobalScopes()->create([
            'team_id' => $this->team->id, 'channel_id' => NotifyChannel::withoutGlobalScopes()->value('id'),
            'recipient' => $recipient, 'subject' => 'Hi', 'body_preview' => 'Hello', 'status' => 'queued',
        ]);
    }

    public function test_a_permanent_smtp_refusal_fails_at_once_and_a_temporary_one_is_retried(): void
    {
        Mail::shouldReceive('to->send')->once()->andThrow(new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 No such user".', 550));
        $log = $this->emailLog();
        app(NotifyDispatcher::class)->dispatch($log);
        $this->assertSame('failed', $log->fresh()->status);
        $this->assertStringContainsString('refused the message permanently', $log->fresh()->failure_reason);

        Mail::shouldReceive('to->send')->once()->andThrow(new TransportException('Expected response code "250" but got code "421", with message "421 try later".', 421));
        $second = $this->emailLog('busy@example.test'); // the first address is now a known hard bounce
        app(NotifyDispatcher::class)->dispatch($second);
        $this->assertSame('retrying', $second->fresh()->status);
    }

    private function schedule(array $overrides = []): NotifySchedule
    {
        $template = NotifyTemplate::create(['team_id' => $this->team->id, 'name' => 'Digest', 'subject' => 'Weekly digest', 'body' => "Here is your digest.\nOwner: {{ owner }}"]);
        $rule = NotifyRule::create(['team_id' => $this->team->id, 'template_id' => $template->id, 'channel_id' => NotifyChannel::withoutGlobalScopes()->value('id'), 'trigger_event' => 'schedule.digest']);

        return NotifySchedule::create(array_merge([
            'team_id' => $this->team->id, 'rule_id' => $rule->id, 'name' => 'Monday', 'cron_expression' => '0 9 * * 1',
            'timezone' => 'UTC', 'recipients' => ['a@example.test', 'b@example.test'], 'is_active' => true,
        ], $overrides));
    }

    public function test_schedule_logs_carry_rule_and_event_and_are_enqueued_at_once(): void
    {
        Carbon::setTestNow('2026-08-10 09:00:00'); // a Monday
        $schedule = $this->schedule();

        $this->artisan('notify:dispatch-schedules')->assertExitCode(0);

        $log = NotifyLog::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($schedule->rule_id, $log->rule_id);
        $this->assertSame('schedule.digest', $log->event);
        $this->assertSame('Weekly digest', $log->subject);
        $this->assertStringNotContainsString('{{', (string) $log->body_preview);
        Queue::assertPushed(DeliverNotifyLog::class, 2);
    }

    public function test_a_run_missed_within_the_hour_is_caught_up_once_and_an_older_one_is_skipped(): void
    {
        Carbon::setTestNow('2026-08-10 09:20:00');
        $this->schedule(['next_run_at' => '2026-08-10 09:00:00']);
        $this->artisan('notify:dispatch-schedules');
        $this->artisan('notify:dispatch-schedules');
        $this->assertSame(2, NotifyLog::withoutGlobalScopes()->count(), 'caught up once, for both recipients');

        NotifyLog::withoutGlobalScopes()->delete();
        $old = $this->schedule(['name' => 'Old', 'next_run_at' => '2026-08-10 07:00:00']);
        $this->artisan('notify:dispatch-schedules');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count(), 'a run missed by more than an hour is not sent late');
        $this->assertTrue($old->fresh()->next_run_at->greaterThan(now()));
    }

    public function test_the_sweeper_closes_events_whose_routing_never_finished(): void
    {
        $event = NotifyInboundEvent::withoutGlobalScopes()->create(['team_id' => $this->team->id, 'platform' => 'sheet', 'idempotency_key' => 'old', 'payload' => [], 'trigger_event' => 'sheet.mention', 'verified_at' => now(), 'status' => 'received']);
        NotifyInboundEvent::withoutGlobalScopes()->whereKey($event->id)->update(['created_at' => now()->subMinutes(30)]);

        $this->artisan('notify:dispatch-queued')->assertExitCode(0);

        $this->assertSame('failed', $event->fresh()->status);
    }

    public function test_delivery_jobs_and_the_heartbeat_run_under_the_essential_only_order_and_their_locks_expire(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $needed = ['notify:dispatch-queued', 'notify:dispatch-schedules', 'notify:heartbeat'];
        $this->assertNotEmpty(config('dot_cron.essential'));

        foreach ($needed as $command) {
            $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, $command));
            $this->assertNotNull($event, "{$command} is scheduled");
            $this->assertTrue(EssentialCron::isEssential($event), "{$command} is essential");
            $this->assertTrue($event->filtersPass($this->app), "{$command} still runs while essential-only is on");

            if ($command !== 'notify:heartbeat') {
                $this->assertSame(5, $event->expiresAt, "{$command}'s overlap lock expires after five minutes");
            }
        }

        $this->artisan('notify:heartbeat')->assertExitCode(0);
        $this->assertEqualsWithDelta(now()->timestamp, Cache::get(Heartbeat::KEY), 2);
    }
}
