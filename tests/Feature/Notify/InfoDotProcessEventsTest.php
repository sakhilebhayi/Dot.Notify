<?php

namespace Tests\Feature\Notify;

use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\Team;
use App\Models\User;
use App\Services\Notify\EventEnabler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * InfoDot knowledge to execution, Phase 3 (Notify): reminders for business process steps. InfoDot signs with its own
 * ingest secret; a company that switched the events on gets one email per reminder, to a member only, with the step and
 * process names and a link back to InfoDot, never the step's instructions.
 */
class InfoDotProcessEventsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'infodot-ingest-secret-for-tests';

    private const ACME = '44444444-4444-4444-8444-444444444444';

    private const PERSON = '55555555-5555-4555-8555-555555555555';

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        config(['notify.ingest.secrets' => ['infodot' => self::SECRET], 'notify.ingest.rate_limit_per_minute' => 1000]);
        config(['ecosystem.infodot' => ['redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'platform' => 'notify', 'secret' => 'svc', 'timeout' => 2, 'provision' => true, 'entitlement_check' => true]]);
        config(['ecosystem.platforms.infodot.url' => 'https://infodot.co.za']);

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Mail']);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://infodot.test/api/ecosystem/companies/*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $member = ($query['member'] ?? null) === self::PERSON ? ['role' => 'editor'] : null;

            return Http::response(['contract' => 2, 'company' => ['uuid' => self::ACME, 'personal' => false],
                'platforms' => [['key' => 'notify', 'entitled' => true, 'status' => 'active']]] + (isset($query['member']) ? ['member' => $member] : []));
        }]);
    }

    private function send(array $override = []): TestResponse
    {
        $body = array_replace_recursive([
            'platform' => 'infodot',
            'company_uuid' => self::ACME,
            'event' => 'process.step_overdue',
            'recipient' => ['email' => 'nomsa@acme.test', 'user_uuid' => self::PERSON],
            'data' => [
                'process_name' => 'Taking on a new client', 'step_title' => 'Send the welcome letter', 'run_label' => 'Mokoena Traders',
                'assignee_name' => 'Nomsa', 'due_date' => '8 Dec 2026', 'url' => 'https://infodot.co.za/business/x/processes/runs/1#step-1',
                'instructions' => 'Private working notes',
            ],
            'idempotency_key' => 'process-step:abc:overdue:2026-12-08:7',
        ], $override);
        $raw = json_encode($body);
        $ts = now()->timestamp;

        return $this->call('POST', '/api/ingest/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => $ts,
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, self::SECRET),
        ], $raw);
    }

    public function test_the_three_process_events_are_infodots_own(): void
    {
        $catalogue = config('notify_events.platforms.infodot');

        $this->assertSame(['process.step_assigned', 'process.step_due_soon', 'process.step_overdue'], array_keys($catalogue));
        foreach ($catalogue as $definition) {
            $this->assertSame('members', $definition['audience']);
            $this->assertNotContains('instructions', $definition['data']);
        }
    }

    public function test_a_switched_on_reminder_is_sent_once_with_the_link_and_without_the_instructions(): void
    {
        app(EventEnabler::class)->enablePlatform($this->team, 'infodot');

        $this->send()->assertStatus(202)->assertJsonPath('status', 'routed');
        $this->send()->assertStatus(200);

        $log = NotifyLog::withoutGlobalScopes()->sole();
        $this->assertSame('nomsa@acme.test', $log->recipient);
        $this->assertSame('Overdue: Send the welcome letter', $log->subject);
        $body = (string) ($log->body ?? $log->body_preview);
        $this->assertStringContainsString('https://infodot.co.za/business/x/processes/runs/1#step-1', $body);
        $this->assertStringNotContainsString('Private working notes', $body);
    }

    public function test_a_business_that_has_not_switched_them_on_gets_nothing(): void
    {
        $this->send()->assertStatus(202)->assertJsonPath('status', 'no_rule');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count());
    }

    public function test_someone_outside_the_business_is_refused(): void
    {
        app(EventEnabler::class)->enablePlatform($this->team, 'infodot');

        $this->send(['recipient' => ['email' => 'stranger@elsewhere.test', 'user_uuid' => (string) Str::uuid()], 'idempotency_key' => 'other'])
            ->assertStatus(422)->assertJsonPath('error', 'recipient_not_member');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count());
    }

    public function test_another_platform_cannot_send_infodots_events(): void
    {
        app(EventEnabler::class)->enablePlatform($this->team, 'infodot');
        config(['notify.ingest.secrets' => ['infodot' => self::SECRET, 'tasks' => 'tasks-secret']]);
        $raw = json_encode(['platform' => 'tasks', 'company_uuid' => self::ACME, 'event' => 'process.step_overdue',
            'recipient' => ['email' => 'nomsa@acme.test', 'user_uuid' => self::PERSON], 'idempotency_key' => 'x']);
        $ts = now()->timestamp;

        $this->call('POST', '/api/ingest/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => $ts, 'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, 'tasks-secret'),
        ], $raw)->assertStatus(202)->assertJsonPath('status', 'no_rule');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count());
    }
}
