<?php

namespace Tests\Feature\Notify;

use App\Models\NotifyChannel;
use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifyTemplate;
use App\Models\NotifyWebhook;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Covers the inbound webhook endpoint (POST /webhooks/{token}) added to
 * close the gap flagged in wiki.md: NotifyWebhook issued tokens but nothing
 * ever verified a request against them. This is the highest-value test
 * file in this pass since it's a real, unauthenticated security boundary.
 */
class WebhookInboundTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private NotifyWebhook $webhook;

    protected function setUp(): void
    {
        parent::setUp();
        // EA-2 (R-06): logs are enqueued at once; these tests look at the rows, not at delivery.
        Queue::fake();

        $user = User::factory()->withPersonalTeam()->create();
        $this->team = $user->currentTeam;

        // EA-1 (S-05, S-06): signatures carry a timestamp, and a webhook may only address people in the company.
        $this->freezeTime();
        $this->withHeader('X-Dot-Timestamp', (string) now()->timestamp);
        $this->team->users()->attach(User::factory()->create(['email' => 'ops@example.com']), ['role' => 'editor']);

        $this->webhook = NotifyWebhook::create([
            'team_id' => $this->team->id,
            'name' => 'Stripe Events',
            'source' => 'Stripe',
            'event_map' => [
                'payment.failed' => 'payment.failed',
            ],
        ]);
    }

    private function sign(array $payload, ?string $secret = null): array
    {
        $body = json_encode($payload);
        $secret = $secret ?? $this->webhook->signing_secret;
        $signature = hash_hmac('sha256', now()->timestamp.'.'.$body, $secret);

        return [$body, $signature];
    }

    public function test_valid_signature_is_accepted_and_recorded(): void
    {
        $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com'];
        [, $signature] = $this->sign($payload);

        $response = $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => $signature]
        );

        $response->assertStatus(200);

        $this->assertDatabaseHas('notify_inbound_events', [
            'notify_webhook_id' => $this->webhook->id,
            'source_event' => 'payment.failed',
        ]);

        $event = NotifyInboundEvent::first();
        $this->assertNotNull($event->verified_at);
        // No NotifyRule exists for "payment.failed" in this test, so the
        // event is recorded and verified but not routed anywhere.
        $this->assertEquals('ignored', $event->status);
    }

    public function test_valid_signature_with_matching_rule_creates_notify_log(): void
    {
        $channel = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Ops Email']);
        $template = NotifyTemplate::create([
            'team_id' => $this->team->id,
            'name' => 'Payment Failed',
            'body' => 'Payment failed for {{ recipient }}',
            'channel_type' => 'email',
        ]);
        NotifyRule::create([
            'team_id' => $this->team->id,
            'template_id' => $template->id,
            'channel_id' => $channel->id,
            'trigger_event' => 'payment.failed',
            'is_active' => true,
        ]);

        $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com'];
        [, $signature] = $this->sign($payload);

        $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => $signature]
        )->assertStatus(200);

        $this->assertDatabaseHas('notify_logs', [
            'team_id' => $this->team->id,
            'recipient' => 'ops@example.com',
            'status' => 'queued',
        ]);

        $event = NotifyInboundEvent::first();
        $this->assertEquals('routed', $event->status);
        $this->assertNotNull($event->notify_log_id);
        $this->assertSame(
            NotifyRule::where('trigger_event', 'payment.failed')->value('id'),
            NotifyLog::first()->rule_id,
        );
    }

    /** An outside system names its events as it likes; a name that is too long must not turn into an error it retries for ever. */
    public function test_a_very_long_event_name_is_recorded_and_not_an_error(): void
    {
        $payload = ['event' => str_repeat('long.', 100), 'recipient' => 'ops@example.com'];
        [, $signature] = $this->sign($payload);

        $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, ['X-Dot-Signature' => $signature])->assertStatus(200);

        $event = NotifyInboundEvent::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('ignored', $event->status);
        $this->assertSame(255, mb_strlen($event->source_event));
    }

    public function test_rate_ceiling_stops_further_notify_logs_once_exceeded(): void
    {
        $channel = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Ops Email']);
        $template = NotifyTemplate::create([
            'team_id' => $this->team->id,
            'name' => 'Payment Failed',
            'body' => 'Payment failed for {{ recipient }}',
            'channel_type' => 'email',
        ]);
        NotifyRule::create([
            'team_id' => $this->team->id,
            'template_id' => $template->id,
            'channel_id' => $channel->id,
            'trigger_event' => 'payment.failed',
            'rate_ceiling_per_hour' => 2,
            'is_active' => true,
        ]);

        // Each request is a distinct delivery (a repeated signature is a replay and creates nothing).
        for ($i = 0; $i < 2; $i++) {
            $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com', 'n' => $i];
            [, $signature] = $this->sign($payload);
            $this->postJson(
                "/webhooks/{$this->webhook->endpoint_token}",
                $payload,
                ['X-Dot-Signature' => $signature]
            )->assertStatus(200);
        }

        $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com', 'n' => 2];
        [, $signature] = $this->sign($payload);

        $this->assertSame(2, NotifyLog::where('team_id', $this->team->id)->count());

        // The third crosses the ceiling: recorded and verified, but not routed.
        $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => $signature]
        )->assertStatus(200);

        $this->assertSame(2, NotifyLog::where('team_id', $this->team->id)->count(), 'A third notification should be blocked by the rate ceiling.');

        $thirdEvent = NotifyInboundEvent::orderByDesc('id')->first();
        $this->assertSame('ignored', $thirdEvent->status);
        $this->assertStringContainsString('Rate ceiling', $thirdEvent->note);
    }

    public function test_invalid_signature_is_rejected_with_generic_401(): void
    {
        $payload = ['event' => 'payment.failed'];
        [$body] = $this->sign($payload);

        $response = $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => 'deadbeef'.hash_hmac('sha256', $body, 'wrong-secret')]
        );

        $response->assertStatus(401);
        $this->assertDatabaseCount('notify_inbound_events', 0);
        $this->assertDatabaseCount('notify_logs', 0);
    }

    public function test_missing_signature_is_rejected(): void
    {
        $response = $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            ['event' => 'payment.failed']
        );

        $response->assertStatus(401);
        $this->assertDatabaseCount('notify_inbound_events', 0);
    }

    public function test_unknown_token_returns_same_generic_response_as_invalid_signature(): void
    {
        $payload = ['event' => 'payment.failed'];
        [$body, $validSignatureForRealWebhook] = $this->sign($payload);

        $unknownTokenResponse = $this->postJson(
            '/webhooks/this-token-does-not-exist',
            $payload,
            ['X-Dot-Signature' => $validSignatureForRealWebhook]
        );

        $badSignatureResponse = $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => hash_hmac('sha256', $body, 'not-the-real-secret')]
        );

        $unknownTokenResponse->assertStatus(401);
        $badSignatureResponse->assertStatus(401);
        $this->assertEquals(
            $badSignatureResponse->json(),
            $unknownTokenResponse->json(),
            'An unknown token must be indistinguishable from a known token with a bad signature.'
        );
        $this->assertDatabaseCount('notify_inbound_events', 0);
    }

    public function test_inactive_webhook_is_rejected_like_an_invalid_signature(): void
    {
        $this->webhook->update(['is_active' => false]);

        $payload = ['event' => 'payment.failed'];
        [, $signature] = $this->sign($payload);

        $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => $signature]
        )->assertStatus(401);
    }

    public function test_endpoint_is_rate_limited(): void
    {
        $payload = ['event' => 'payment.failed'];
        [, $signature] = $this->sign($payload);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson(
                "/webhooks/{$this->webhook->endpoint_token}",
                $payload,
                ['X-Dot-Signature' => $signature]
            )->assertStatus(200);
        }

        $this->postJson(
            "/webhooks/{$this->webhook->endpoint_token}",
            $payload,
            ['X-Dot-Signature' => $signature]
        )->assertStatus(429);
    }

    private function rule(): void
    {
        $channel = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Ops Email']);
        $template = NotifyTemplate::create(['team_id' => $this->team->id, 'name' => 'Payment Failed', 'subject' => 'Failed: {{ invoice }}', 'body' => 'Payment failed for {{ invoice }}', 'channel_type' => 'email']);
        NotifyRule::create(['team_id' => $this->team->id, 'template_id' => $template->id, 'channel_id' => $channel->id, 'trigger_event' => 'payment.failed', 'is_active' => true]);
    }

    public function test_a_stale_timestamp_is_rejected(): void
    {
        $payload = ['event' => 'payment.failed'];
        $body = json_encode($payload);
        $old = now()->timestamp - 301;

        $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, [
            'X-Dot-Timestamp' => (string) $old,
            'X-Dot-Signature' => hash_hmac('sha256', $old.'.'.$body, $this->webhook->signing_secret),
        ])->assertStatus(401);

        $this->assertSame(0, NotifyInboundEvent::count());
    }

    public function test_a_body_only_signature_is_no_longer_accepted(): void
    {
        $payload = ['event' => 'payment.failed'];

        $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, [
            'X-Dot-Signature' => hash_hmac('sha256', json_encode($payload), $this->webhook->signing_secret),
        ])->assertStatus(401);
    }

    public function test_a_replayed_request_creates_nothing_the_second_time(): void
    {
        $this->rule();
        $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com', 'invoice' => 'INV-1'];
        [, $signature] = $this->sign($payload);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, ['X-Dot-Signature' => 'sha256='.$signature])->assertStatus(200);
        }

        $this->assertSame(1, NotifyInboundEvent::count());
        $this->assertSame(1, NotifyLog::count());
    }

    public function test_a_recipient_outside_the_company_is_refused_and_nothing_is_sent(): void
    {
        $this->rule();
        $payload = ['event' => 'payment.failed', 'recipient' => 'stranger@elsewhere.test', 'invoice' => 'INV-2'];
        [, $signature] = $this->sign($payload);

        $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, ['X-Dot-Signature' => $signature])->assertStatus(200);

        $this->assertSame(0, NotifyLog::count());
        $this->assertSame('ignored', NotifyInboundEvent::first()->status);
    }

    public function test_secret_looking_fields_are_masked_and_the_log_carries_the_event_and_a_rendered_subject(): void
    {
        $this->rule();
        $payload = ['event' => 'payment.failed', 'recipient' => 'ops@example.com', 'invoice' => 'INV-3', 'api_key' => 'sk_live_supersecret'];
        [, $signature] = $this->sign($payload);

        $this->postJson("/webhooks/{$this->webhook->endpoint_token}", $payload, ['X-Dot-Signature' => $signature])->assertStatus(200);

        $this->assertStringNotContainsString('sk_live_supersecret', json_encode(NotifyInboundEvent::first()->payload));
        $log = NotifyLog::first();
        $this->assertSame('payment.failed', $log->event);
        $this->assertSame('Failed: INV-3', $log->subject);
    }
}
