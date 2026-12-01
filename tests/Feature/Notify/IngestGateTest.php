<?php

namespace Tests\Feature\Notify;

use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifyTemplate;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * EA-1 (S-01, S-02, S-03, S-04, S-11): what a calling platform may do once its signature is proved.
 */
class IngestGateTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET = 'sheet-ingest-secret-for-tests';

    private const PROJECTS = 'projects-ingest-secret-for-tests';

    private const ACME = '44444444-4444-4444-8444-444444444444';

    private const PERSON = '55555555-5555-4555-8555-555555555555';

    private Team $team;

    private User $owner;

    private NotifyChannel $email;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        config(['notify.ingest.secrets' => ['sheet' => self::SHEET, 'projects' => self::PROJECTS, 'tasks' => 'tasks-secret', 'auction' => 'auction-secret'], 'notify.ingest.rate_limit_per_minute' => 1000]);
        config(['ecosystem.infodot' => ['redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'platform' => 'notify', 'secret' => 'svc', 'timeout' => 2, 'provision' => true, 'entitlement_check' => true]]);

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->email = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Mail']);
        $template = NotifyTemplate::create(['team_id' => $this->team->id, 'name' => 'Mention', 'subject' => 'You were mentioned', 'body' => '{{ who }} mentioned you.']);
        NotifyRule::create(['team_id' => $this->team->id, 'template_id' => $template->id, 'channel_id' => $this->email->id, 'trigger_event' => 'sheet.mention']);

        $this->infodot(sheetHeld: true);
    }

    /** InfoDot's read endpoint: what Acme holds, and (for ?member=) whether the person is in it. */
    private function infodot(?bool $sheetHeld, ?array $member = null, bool $down = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://infodot.test/api/ecosystem/companies/*' => function ($request) use ($sheetHeld, $member, $down) {
            if ($down) {
                return Http::response('', 503);
            }

            $rows = [['key' => 'notify', 'entitled' => true, 'status' => 'active']];
            if ($sheetHeld !== null) {
                $rows[] = ['key' => 'sheet', 'entitled' => $sheetHeld, 'status' => $sheetHeld ? 'active' : 'none'];
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['contract' => 2, 'company' => ['uuid' => self::ACME, 'personal' => false], 'platforms' => $rows]
                + (isset($query['member']) ? ['member' => $member] : []));
        }]);
    }

    private function send(array $override = [], string $platform = 'sheet', string $secret = self::SHEET, array $headers = []): TestResponse
    {
        $body = array_replace_recursive([
            'platform' => $platform,
            'company_uuid' => self::ACME,
            'event' => 'sheet.mention',
            'recipient' => ['email' => $this->owner->email],
            'data' => ['who' => 'Bongani'],
            'idempotency_key' => (string) Str::uuid(),
        ], $override);
        $raw = json_encode($body);
        $ts = now()->timestamp;
        $signed = ($headers['HTTP_X_INFODOT_SIGNATURE_VERSION'] ?? null) === '2' ? $ts.'.POST./api/ingest/events.'.$raw : $ts.'.'.$raw;

        return $this->call('POST', '/api/ingest/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => $ts,
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $signed, $secret),
        ] + $headers, $raw);
    }

    public function test_a_member_of_the_company_receives_the_event(): void
    {
        $this->send()->assertStatus(202)->assertJsonPath('status', 'routed');
        $this->assertSame($this->owner->email, NotifyLog::withoutGlobalScopes()->firstOrFail()->recipient);
    }

    public function test_a_company_that_does_not_hold_the_sending_platform_is_refused(): void
    {
        $this->infodot(sheetHeld: false);

        $this->send()->assertStatus(403)->assertJsonPath('error', 'platform_not_held');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count());
    }

    public function test_no_answer_from_infodot_does_not_stop_delivery(): void
    {
        $this->infodot(sheetHeld: null, down: true);

        $this->send()->assertStatus(202);
    }

    public function test_an_outside_address_is_refused_for_an_uncatalogued_event(): void
    {
        $this->send(['recipient' => ['email' => 'stranger@elsewhere.test']])->assertStatus(422)->assertJsonPath('error', 'recipient_not_member');
        $this->assertSame(0, NotifyLog::withoutGlobalScopes()->count());
    }

    public function test_a_person_infodot_confirms_is_accepted_and_one_it_denies_is_refused(): void
    {
        $this->infodot(sheetHeld: true, member: ['role' => 'editor']);
        $this->send(['recipient' => ['email' => 'nomsa@acme.test', 'user_uuid' => self::PERSON]])->assertStatus(202);

        $this->infodot(sheetHeld: true, member: null);
        $this->send(['recipient' => ['email' => 'zola@acme.test', 'user_uuid' => '66666666-6666-4666-8666-666666666666']])
            ->assertStatus(422)->assertJsonPath('error', 'recipient_not_member');
    }

    public function test_membership_infodot_cannot_confirm_is_answered_503_so_the_platform_retries(): void
    {
        $this->infodot(sheetHeld: null, down: true);

        $this->send(['recipient' => ['email' => 'nomsa@acme.test', 'user_uuid' => self::PERSON]])
            ->assertStatus(503)->assertHeader('Retry-After', '60')->assertJsonPath('error', 'membership_unknown');
    }

    public function test_a_known_person_must_be_addressed_at_their_own_address(): void
    {
        User::factory()->create(['email' => 'nomsa@acme.test', 'infodot_user_uuid' => self::PERSON]);
        $this->infodot(sheetHeld: true, member: ['role' => 'editor']);

        $this->send(['recipient' => ['email' => 'attacker@elsewhere.test', 'user_uuid' => self::PERSON]])
            ->assertStatus(422)->assertJsonPath('error', 'recipient_not_member');
    }

    public function test_an_event_name_belongs_to_the_first_platform_that_sent_it(): void
    {
        // An event name outside the catalogue (sheet.* and projects.* are catalogued families since EA-2).
        $this->send(['event' => 'acme.alert'])->assertStatus(202);

        // Dot.Projects holds its own secret, but acme.alert was first sent by Dot.Sheet.
        $this->send(['event' => 'acme.alert'], 'projects', self::PROJECTS)->assertStatus(422)->assertJsonPath('error', 'event_belongs_to_another_platform');
        $this->assertSame('sheet', DB::table('notify_event_owners')->where('event', 'acme.alert')->value('platform'));
    }

    public function test_a_catalogued_event_may_address_someone_outside_the_company(): void
    {
        config(['notify.ingest.secrets.auction' => 'auction-secret']);

        $this->send([
            'platform' => 'auction', 'event' => 'auction.outbid', 'recipient' => ['email' => 'bidder@elsewhere.test'],
            'data' => ['auction_title' => 'Lot 4', 'url' => 'https://auction.infodot.app/lots/4'],
        ], 'auction', 'auction-secret')->assertStatus(202);
    }

    public function test_the_owner_can_switch_the_member_check_off(): void
    {
        config(['notify.ingest.recipients' => 'any']);

        $this->send(['recipient' => ['email' => 'stranger@elsewhere.test']])->assertStatus(202);
    }

    public function test_the_caller_cannot_move_an_email_rule_onto_a_webhook_channel(): void
    {
        NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'webhook', 'name' => 'Hook', 'config' => ['url' => 'https://hooks.example.com/x']]);
        $second = NotifyChannel::create(['team_id' => $this->team->id, 'type' => 'email', 'name' => 'Second mail']);

        $this->send(['channel' => 'Hook'])->assertStatus(202);
        $this->assertSame($this->email->id, NotifyLog::withoutGlobalScopes()->latest('id')->first()->channel_id);

        // Another channel of the same kind may still be chosen.
        $this->send(['channel' => 'Second mail'])->assertStatus(202);
        $this->assertSame($second->id, NotifyLog::withoutGlobalScopes()->latest('id')->first()->channel_id);
    }

    public function test_the_previous_secret_is_accepted_during_a_rotation_and_a_version_2_signature_works(): void
    {
        config(['notify.ingest.previous_secrets' => ['sheet' => 'old-sheet-secret']]);

        $this->send([], 'sheet', 'old-sheet-secret')->assertStatus(202);
        $this->send([], 'sheet', 'never-issued')->assertStatus(401);
        $this->send([], 'sheet', self::SHEET, ['HTTP_X_INFODOT_SIGNATURE_VERSION' => '2'])->assertStatus(202);
    }

    public function test_a_version_2_signature_does_not_verify_for_another_path(): void
    {
        $raw = json_encode(['platform' => 'sheet', 'company_uuid' => self::ACME, 'event' => 'sheet.mention', 'recipient' => ['email' => $this->owner->email], 'idempotency_key' => 'v2']);
        $ts = now()->timestamp;

        $this->call('POST', '/api/ingest/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INFODOT_TIMESTAMP' => $ts,
            'HTTP_X_INFODOT_SIGNATURE_VERSION' => '2',
            'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.POST./api/other.'.$raw, self::SHEET),
        ], $raw)->assertStatus(401);
    }
}
