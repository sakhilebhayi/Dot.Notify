<?php

namespace Tests\Feature\Notify;

use App\Livewire\Notify\TemplateEditor;
use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifySchedule;
use App\Models\NotifySuppression;
use App\Models\NotifyTemplate;
use App\Models\User;
use App\Services\NotifyDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * EA-8: the fixes that followed the independent re-score.
 */
class Ea8FixesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function emailLog($team, array $channel = []): NotifyLog
    {
        $ch = NotifyChannel::create($channel + ['team_id' => $team->id, 'type' => 'email', 'name' => 'Mail']);

        return NotifyLog::withoutGlobalScopes()->create([
            'team_id' => $team->id, 'channel_id' => $ch->id, 'recipient' => 'a@example.test', 'subject' => 'S',
            'body_preview' => 'B', 'notification_type' => 'transactional', 'status' => 'queued',
        ]);
    }

    public function test_a_schedule_in_another_time_zone_next_runs_at_its_own_nine_o_clock_in_utc(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $template = NotifyTemplate::create(['team_id' => $team->id, 'name' => 'T', 'subject' => 'S', 'body' => 'B', 'channel_type' => 'email']);
        $channel = NotifyChannel::create(['team_id' => $team->id, 'type' => 'email', 'name' => 'M']);
        $rule = NotifyRule::create(['team_id' => $team->id, 'trigger_event' => 'x.y', 'template_id' => $template->id, 'channel_id' => $channel->id, 'is_active' => true]);
        $schedule = NotifySchedule::create(['team_id' => $team->id, 'rule_id' => $rule->id, 'name' => 'Daily', 'cron_expression' => '0 9 * * *', 'timezone' => 'Africa/Johannesburg', 'recipients' => ['a@example.test'], 'is_active' => true]);

        $next = $schedule->nextRunAfter(Carbon::parse('2026-12-02 00:00:00', 'UTC'));

        $this->assertSame('2026-12-02 07:00:00', $next->format('Y-m-d H:i:s'), '09:00 in Johannesburg is 07:00 UTC');

        $schedule->update(['next_run_at' => $next]);
        $this->assertSame('2026-12-02 07:00:00', $schedule->fresh()->next_run_at->format('Y-m-d H:i:s'));
    }

    public function test_only_a_dead_address_is_suppressed_everywhere(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;

        foreach (['554 5.7.1 Message rejected as spam' => 554, '552 5.2.2 Mailbox full' => 552, '550 5.7.1 blocked by reputation policy' => 550] as $text => $code) {
            Mail::shouldReceive('to->send')->once()->andThrow(new TransportException($text, $code));
            app(NotifyDispatcher::class)->dispatch($this->emailLog($team));
        }

        $this->assertSame(0, NotifySuppression::count(), 'a refusal of the message says nothing about the address');
    }

    public function test_a_message_that_was_sent_is_not_sent_again_when_its_record_cannot_be_saved(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $log = $this->emailLog($team);
        Mail::fake();

        $failing = true;
        NotifyLog::updating(function (NotifyLog $row) use (&$failing) {
            if ($failing && $row->status === 'sent') {
                throw new \RuntimeException('disk full');
            }
        });

        app(NotifyDispatcher::class)->dispatch($log);

        Mail::assertSentCount(1);
        $this->assertSame('sending', $log->fresh()->status, 'left for the sweeper to report as outcome unknown, not retried');
        $failing = false;
    }

    public function test_a_channel_switched_off_after_queueing_does_not_send(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $log = $this->emailLog($team, ['is_active' => false]);
        Mail::fake();

        app(NotifyDispatcher::class)->dispatch($log);

        Mail::assertNothingSent();
        $this->assertSame('failed', $log->fresh()->status);
        $this->assertStringContainsString('switched off', (string) $log->fresh()->failure_reason);
    }

    public function test_a_person_with_no_current_company_sees_no_rows(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        NotifyChannel::create(['team_id' => $owner->currentTeam->id, 'type' => 'email', 'name' => 'Theirs']);

        $stranger = User::factory()->create(['current_team_id' => null]);
        Auth::login($stranger);

        $this->assertSame(0, NotifyChannel::count());
    }

    public function test_the_ai_draft_is_limited_per_person_and_only_for_known_channel_types(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user);
        config(['services.anthropic.key' => '']);

        Livewire::test(TemplateEditor::class)
            ->set('purpose', 'welcome')
            ->set('channelType', 'carrier-pigeon')
            ->call('generate')
            ->assertHasErrors('channelType');

        RateLimiter::clear('notify-ai-draft:'.$user->id);
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit('notify-ai-draft:'.$user->id, 3600);
        }

        Livewire::test(TemplateEditor::class)
            ->set('purpose', 'welcome')
            ->set('channelType', 'email')
            ->call('generate')
            ->assertSet('aiError', 'You have asked for a lot of drafts. Try again in a little while, or write the template yourself.');
    }

    public function test_the_suppression_can_be_cleared_for_one_address(): void
    {
        NotifySuppression::record(NotifySuppression::hash('Gone@Example.test'), null, '', 'hard_bounce');

        $this->artisan('notify:clear-suppression', ['email' => 'gone@example.test'])->expectsOutputToContain('Removed 1')->assertSuccessful();

        $this->assertSame(0, NotifySuppression::count());
    }
}
