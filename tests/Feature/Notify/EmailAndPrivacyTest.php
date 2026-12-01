<?php

namespace Tests\Feature\Notify;

use App\Actions\Jetstream\DeleteUser;
use App\Mail\NotifyMessage;
use App\Models\NotifyChannel;
use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use App\Models\NotifySuppression;
use App\Models\Team;
use App\Models\User;
use App\Services\NotifyDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * EA-3: email (E-01, E-03, R-04 suppression) and data protection (D-01..D-04).
 */
class EmailAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private NotifyChannel $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $this->team->forceFill(['name' => 'Acme Ltd'])->save();
        $this->email = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Mail']);
        DB::table('notify_event_owners')->insert(['event' => 'sheet.mention', 'platform' => 'sheet', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function log(array $attributes = []): NotifyLog
    {
        return NotifyLog::withoutGlobalScopes()->create($attributes + [
            'team_id' => $this->team->id, 'channel_id' => $this->email->id, 'recipient' => 'Amara@Example.test',
            'subject' => 'You were mentioned', 'body_preview' => "Hi <b>Amara</b>\n\nOpen it: https://sheet.infodot.app/s/4 or [click](https://evil.test)",
            'event' => 'sheet.mention', 'notification_type' => 'transactional', 'status' => 'queued',
        ]);
    }

    public function test_the_email_is_branded_escaped_signed_by_its_sender_and_unsubscribable(): void
    {
        Mail::fake();

        app(NotifyDispatcher::class)->dispatch($this->log());

        Mail::assertSent(NotifyMessage::class, function (NotifyMessage $mail) {
            $html = $mail->render();
            $headers = $mail->headers()->text;

            $this->assertStringContainsString('&lt;b&gt;Amara&lt;/b&gt;', $html);
            $this->assertStringNotContainsString('<b>Amara</b>', $html);
            $this->assertStringContainsString('<a href="https://sheet.infodot.app/s/4"', $html);
            $this->assertStringNotContainsString('>click</a>', $html, 'markdown in a payload never becomes a disguised link');
            $this->assertStringContainsString('Acme Ltd', $html);
            $this->assertStringContainsString('Dot.Sheet', $html);
            $this->assertSame('Dot.Sheet via Dot.Notify', $mail->envelope()->from->name);
            $this->assertSame(config('mail.from.address'), $mail->envelope()->from->address);
            $this->assertStringStartsWith('<'.url('/unsubscribe'), $headers['List-Unsubscribe']);
            $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
            $this->assertStringNotContainsString('amara', strtolower($headers['List-Unsubscribe']), 'no address in the link');

            return true;
        });
    }

    public function test_a_security_notice_carries_no_unsubscribe(): void
    {
        Mail::fake();

        app(NotifyDispatcher::class)->dispatch($this->log(['notification_type' => 'security']));

        Mail::assertSent(NotifyMessage::class, fn (NotifyMessage $mail) => $mail->headers()->text === [] && $mail->unsubscribeUrl === '');
    }

    private function unsubscribeUrl(string $event = 'sheet.mention'): string
    {
        return URL::signedRoute('notify.unsubscribe', ['t' => $this->team->id, 'e' => $event, 'h' => NotifySuppression::hash('amara@example.test')]);
    }

    public function test_opening_the_link_only_asks_and_the_post_stops_that_kind_of_email(): void
    {
        $url = $this->unsubscribeUrl();

        $this->get($url)->assertOk()->assertSee('Stop these emails?')->assertSee('Acme Ltd')->assertDontSee('amara');
        $this->assertSame(0, NotifySuppression::count(), 'a GET (a mail scanner) changes nothing');

        $this->post($url)->assertOk()->assertSee("You're unsubscribed", false);
        $this->assertSame('unsubscribed', NotifySuppression::reasonFor('amara@example.test', $this->team->id, 'sheet.mention'));

        Mail::fake();
        $log = $this->log();
        app(NotifyDispatcher::class)->dispatch($log);
        $this->assertSame('suppressed', $log->fresh()->status);
        Mail::assertNothingSent();

        // A security notice still arrives.
        $security = $this->log(['notification_type' => 'security']);
        app(NotifyDispatcher::class)->dispatch($security);
        $this->assertSame('sent', $security->fresh()->status);
    }

    public function test_one_click_from_a_family_notice_stops_the_whole_family_and_company_scope_stops_everything(): void
    {
        $this->post($this->unsubscribeUrl('projects.change_submitted'))->assertOk();
        $this->assertSame('unsubscribed', NotifySuppression::reasonFor('amara@example.test', $this->team->id, 'projects.task_assigned'));
        $this->assertNull(NotifySuppression::reasonFor('amara@example.test', $this->team->id, 'sheet.mention'));

        $this->post($this->unsubscribeUrl(), ['scope' => 'company'])->assertOk()->assertSee('no more emails from Acme Ltd', false);
        $this->assertSame('unsubscribed', NotifySuppression::reasonFor('amara@example.test', $this->team->id, 'anything.else'));

        $other = User::factory()->withPersonalTeam()->create()->currentTeam;
        $this->assertNull(NotifySuppression::reasonFor('amara@example.test', $other->id, 'sheet.mention'), 'another company is not affected');
    }

    public function test_an_unsigned_or_altered_link_is_refused(): void
    {
        $this->get('/unsubscribe?t='.$this->team->id.'&e=x&h='.str_repeat('a', 64))->assertForbidden();
        $this->post(str_replace('t='.$this->team->id, 't=999', $this->unsubscribeUrl()))->assertForbidden();
        $this->assertSame(0, NotifySuppression::count());
    }

    public function test_a_mailbox_that_does_not_exist_is_never_written_to_again(): void
    {
        Mail::shouldReceive('to->send')->once()->andThrow(new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 No such user".', 550));
        app(NotifyDispatcher::class)->dispatch($this->log());

        $this->assertSame('hard_bounce', NotifySuppression::reasonFor('amara@example.test', 999, null));

        $security = $this->log(['notification_type' => 'security']);
        app(NotifyDispatcher::class)->dispatch($security);
        $this->assertSame('suppressed', $security->fresh()->status);
    }

    public function test_marketing_email_is_not_sent_without_consent(): void
    {
        Mail::fake();
        $log = $this->log(['notification_type' => 'marketing']);

        app(NotifyDispatcher::class)->dispatch($log);

        $this->assertSame('suppressed', $log->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_message_previews_and_inbound_payloads_are_encrypted_at_rest(): void
    {
        $log = $this->log();
        NotifyInboundEvent::withoutGlobalScopes()->create(['team_id' => $this->team->id, 'platform' => 'sheet', 'idempotency_key' => 'k', 'payload' => ['recipient' => ['email' => 'amara@example.test']], 'trigger_event' => 'sheet.mention', 'verified_at' => now(), 'status' => 'routed']);

        $this->assertStringNotContainsString('Amara', (string) DB::table('notify_logs')->where('id', $log->id)->value('body_preview'));
        $this->assertStringNotContainsString('amara', (string) DB::table('notify_inbound_events')->value('payload'));
        $this->assertStringContainsString('Amara', $log->fresh()->body_preview);
        $this->assertSame('amara@example.test', NotifyInboundEvent::withoutGlobalScopes()->first()->payload['recipient']['email']);
    }

    public function test_prune_removes_what_is_past_retention_and_keeps_messages_in_flight(): void
    {
        $old = $this->log(['status' => 'sent']);
        $inFlight = $this->log(['status' => 'retrying']);
        $recent = $this->log(['status' => 'sent']);
        NotifyLog::withoutGlobalScopes()->whereIn('id', [$old->id, $inFlight->id])->update(['created_at' => now()->subDays(91)]);
        $event = NotifyInboundEvent::withoutGlobalScopes()->create(['team_id' => $this->team->id, 'platform' => 'sheet', 'idempotency_key' => 'old', 'payload' => [], 'trigger_event' => 'sheet.mention', 'verified_at' => now(), 'status' => 'routed']);
        NotifyInboundEvent::withoutGlobalScopes()->whereKey($event->id)->update(['created_at' => now()->subDays(31)]);

        $this->artisan('notify:prune --dry-run')->expectsOutputToContain('Would remove 1 delivery log rows')->assertSuccessful();
        $this->assertSame(3, NotifyLog::withoutGlobalScopes()->count());

        $this->artisan('notify:prune')->assertSuccessful();

        $this->assertNull(NotifyLog::withoutGlobalScopes()->find($old->id));
        $this->assertNotNull(NotifyLog::withoutGlobalScopes()->find($inFlight->id));
        $this->assertNotNull(NotifyLog::withoutGlobalScopes()->find($recent->id));
        $this->assertSame(0, NotifyInboundEvent::withoutGlobalScopes()->count());
    }

    public function test_a_person_downloads_their_own_data_and_nobody_elses(): void
    {
        $me = User::factory()->withPersonalTeam()->create(['email' => 'amara@example.test']);
        $this->team->users()->attach($me, ['role' => 'editor']);
        $this->log(['recipient' => 'amara@example.test', 'subject' => 'For Amara']);
        $this->log(['recipient' => 'bongani@example.test', 'subject' => 'For Bongani']);

        $response = $this->actingAs($me)->get(route('profile.data-export'));

        $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="dot-notify-my-data.json"');
        $this->assertSame('amara@example.test', $response->json('profile.email'));
        $this->assertSame(['For Amara'], collect($response->json('messages_addressed_to_you'))->pluck('subject')->all());
        $this->assertStringNotContainsString('Bongani', $response->getContent());
        $this->get(route('profile.show'))->assertSee('Download my data');
    }

    public function test_deleting_an_account_deletes_its_in_app_notifications(): void
    {
        $me = User::factory()->withPersonalTeam()->create();
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => $me->getMorphClass(), 'notifiable_id' => $me->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        app(DeleteUser::class)->delete($me);

        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_the_sender_address_never_falls_back_to_an_example_domain(): void
    {
        $this->assertStringEndsWith('@infodot.co.za', (string) config('mail.from.address'));
    }
}
