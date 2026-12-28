<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\NotifyChannel;
use App\Models\NotifyRule;
use App\Models\Team;
use App\Models\User;
use App\Services\Notify\EventEnabler;
use App\Services\Notify\NotifyEventCatalogue;
use App\Sso\NotifyProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Notify follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through the sync the
 * older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way, its owner never is, and a company
 * created this way gets its default notices only when NOTIFY_DEFAULT_RULES is on. The inbound webhook receiver, the
 * ingest API, the unsubscribe link, broadcasting auth and the bell's live update never follow. With Connect off (the
 * default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check and the shell's platform switcher are not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'notify',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'notify',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot (the shell's platform switcher) gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'notify',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->signedIn()->get(route('dashboard'));
    }

    /**
     * The person's browser session, for one request. A test keeps one application for all its requests, and the
     * guards would otherwise hand a later request the person as an earlier one left them (and the guard the earlier
     * route chose as the default); a real request starts new, with the session guard.
     */
    private function signedIn(): static
    {
        Auth::forgetGuards();

        return $this->actingAs($this->user->fresh(), 'web');
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    /** A channel that belongs to the company. */
    private function channelIn(Team $team): NotifyChannel
    {
        return NotifyChannel::withoutGlobalScopes()->create(['team_id' => $team->id, 'type' => 'email', 'name' => 'Acme site office', 'is_active' => true]);
    }

    /** The snapshot of one Livewire component on a page, as the browser holds it. */
    private function snapshot(TestResponse $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("the $component component is not on the page");
    }

    /** The bell on the person's dashboard, as the browser holds it. */
    private function bell(): string
    {
        return $this->snapshot($this->open()->assertOk(), 'notify.notification-bell');
    }

    /**
     * A real Livewire update request to the bell (the test harness skips persistent middleware). By default it is
     * what the page sends when a notice arrives over the websocket: Livewire relays the browser event to the bell.
     *
     * @param  list<array<string, mixed>>|null  $calls
     * @param  array<string, mixed>  $updates
     */
    private function update(string $snapshot, ?array $calls = null, array $updates = []): TestResponse
    {
        $this->signedIn();

        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => $calls ?? [['path' => '', 'method' => '__dispatch', 'params' => [FollowBusinessContext::BELL_EVENT, []]]],
        ]]], ['X-Livewire' => 'true']);
    }

    /** The person pressing the bell: an action, not the page talking to itself. */
    private function press(string $snapshot): TestResponse
    {
        return $this->update($snapshot, [['path' => '', 'method' => 'toggle', 'params' => []]]);
    }

    /** What the company starts with when NOTIFY_DEFAULT_RULES is on: [channels, rules]. */
    private function setUpOf(Team $team): array
    {
        return [NotifyChannel::withoutGlobalScopes()->where('team_id', $team->id)->count(), NotifyRule::withoutGlobalScopes()->where('team_id', $team->id)->count()];
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'notify']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from "team_user"/i', self::plainSql($sql)) === 1));
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_notify_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('notify', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);

        app(NotifyProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_context_is_followed_on_signed_in_pages_and_their_livewire_updates_before_the_company_check(): void
    {
        $router = app('router');

        // Not in the web group: the webhook receiver, the unsubscribe link, sign-in and broadcasting auth are in it.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddleware());

        foreach (['dashboard', 'search', 'connected-apps', 'profile.show', 'teams.show', 'teams.create', 'current-team.update'] as $name) {
            $stack = $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

            $this->assertContains(EnsureCompanyEntitled::class, $stack, $name);
            $this->assertContains(FollowBusinessContext::class, $stack, $name);
            $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $name);
        }

        // Every route that carries the company check carries the follow, and the other way round. (Broadcasting auth
        // reaches the check through EnsureCompanyEntitledForBroadcast and is deliberately left out: see below.)
        foreach ($router->getRoutes() as $route) {
            $stack = $router->gatherRouteMiddleware($route);

            $this->assertSame(in_array(EnsureCompanyEntitled::class, $stack, true), in_array(FollowBusinessContext::class, $stack, true), $route->uri());
        }

        // Livewire runs a page's persistent middleware in the page's own order, so the follow is first there too.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(FollowBusinessContext::class, $persistent);
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
    }

    public function test_public_and_machine_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);

        foreach (['webhooks.receive', 'notify.unsubscribe', 'api.ingest.events', 'health.realtime', 'health.scheduler', 'ecosystem.auth', 'profile.data-export', 'login', 'logout', 'cookies', 'dotsso.callback', 'dotsso.backchannel', 'dotconnect.events', 'dotconnect.health', ...$livewire] as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }

        $broadcasting = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === 'broadcasting/auth');
        $this->assertNotNull($broadcasting);
        $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($broadcasting));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->assertFalse(Gate::forUser($this->user->fresh())->allows('create', [NotifyChannel::class, $team]));
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        $this->assertTrue(Gate::forUser($this->user->fresh())->allows('create', [NotifyChannel::class, $team]));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_notify_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'viewer', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $channel = $this->channelIn($team);
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk()->assertSee('Acme site office');
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $page = $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        // The very page that applied the removal already shows the person's own workspace, not the company's.
        $page->assertDontSee('Acme site office');
        $this->assertFalse(Gate::forUser($person)->allows('view', $team));
        // Nothing but the membership went: the channel stays with the company and stays on.
        $kept = NotifyChannel::withoutGlobalScopes()->findOrFail($channel->id);
        $this->assertSame([$team->id, true], [$kept->team_id, $kept->is_active]);
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        Log::shouldReceive('warning')->once()->with('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $this->user->id]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_only_reads(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $this->open()->assertOk();
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotSays([], null, 'unverified');
        $this->travel(61)->seconds();
        $response = $this->press($bell);

        // The update is stopped before any component runs (this app answers JSON only under api/*, so it is the plain 401).
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('"components"', (string) $response->getContent());
        $this->assertGuest('web');
    }

    // ---- Livewire, the bell's live update and the public and machine routes ----------------------

    public function test_a_livewire_action_follows_before_the_action_runs(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->press($bell)->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_the_bells_live_update_never_follows(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        config(['dotconnect.enabled' => false]);
        $bell = $this->bell();
        config(['dotconnect.enabled' => true]);
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person

        $keys = $this->connectCacheKeys(function () use ($bell): void {
            foreach (range(1, 5) as $_) {
                $this->update($bell)->assertOk()->assertJsonStructure(['components']);
            }
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // The same update carrying anything else is the person working: it follows.
        $this->update($bell, [
            ['path' => '', 'method' => '__dispatch', 'params' => [FollowBusinessContext::BELL_EVENT, []]],
            ['path' => '', 'method' => 'toggle', 'params' => []],
        ])->assertOk();
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_another_browser_event_or_a_changed_field_is_not_taken_for_the_bells_live_update(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        config(['dotconnect.enabled' => false]);
        $bell = $this->bell();
        config(['dotconnect.enabled' => true]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->update($bell, [['path' => '', 'method' => '__dispatch', 'params' => ['notifications-refresh', []]]])->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        $this->travel(61)->seconds();
        $this->update($bell, updates: ['open' => true])->assertOk();
        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_bells_live_update_does_not_wait_on_an_infodot_that_is_down(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        config(['dotconnect.enabled' => false]);
        $bell = $this->bell();
        config(['dotconnect.enabled' => true]);
        $this->hub->down = true;

        $this->update($bell)->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has(FollowBusinessContext::unreachableKey($this->user)));
    }

    public function test_the_live_update_is_the_one_event_the_page_raises_by_itself_and_nothing_polls(): void
    {
        $this->assertStringContainsString("window.Livewire.dispatch('".FollowBusinessContext::BELL_EVENT."')", (string) file_get_contents(resource_path('js/notifications.js')));
        $this->assertStringContainsString("#[On('".FollowBusinessContext::BELL_EVENT."')]", (string) file_get_contents(app_path('Livewire/Notify/NotificationBell.php')));

        // Dot.Notify has no timers: were one added, it would follow on every tick until it is named here on purpose.
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($views as $view) {
            $this->assertStringNotContainsString('wire:poll', (string) file_get_contents($view->getPathname()), $view->getPathname());
        }
    }

    public function test_public_and_machine_endpoints_do_no_work_even_for_a_signed_in_member_or_a_remembered_browser(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]); // a followed request would remove the person
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;

        $visit = function (): void {
            $this->get(route('terms.show'))->assertOk();
            $this->get(route('policy.show'))->assertOk();
            $this->get(route('cookies'))->assertOk();
            $this->get('/')->assertOk();
            $this->get('/up');
            $this->get(route('health.scheduler'));
            // Each refuses in its own way (no signature, unknown token): what matters is that none of them follows.
            $this->post(route('webhooks.receive', 'no-such-token'), ['event' => 'x']);
            $this->get(route('notify.unsubscribe'));
            $this->post(route('notify.unsubscribe'));
            $this->postJson(route('api.ingest.events'), ['event' => 'x']);
            $this->post('/broadcasting/auth', ['channel_name' => 'private-App.Models.User.'.$this->user->id, 'socket_id' => '1.1']);
        };

        $keys = $this->connectCacheKeys(function () use ($visit, $recaller): void {
            // A browser that carries a "remember me" cookie from this site, and no session.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller);
            $visit();

            // A member of the company, signed in.
            $this->signedIn();
            $visit();
            $this->get(route('profile.data-export'));
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $token = $this->user->createToken('reader', ['read'])->plainTextToken;

        $this->withToken($token)->get(route('dashboard'));

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_jetstreams_pages_follow_too(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->signedIn()->get(route('profile.show'))->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(NotifyProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(NotifyProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(NotifyProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->channelIn($team);
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk()->assertSee('Acme site office');

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        // No page was opened in between, and InfoDot is not asked again: the next page is already the person's own.
        $asked = $this->hub->hits['context'];
        $this->flushHeaders();
        $this->open()->assertOk()->assertDontSee('Acme site office');
        $this->assertSame($asked, $this->hub->hits['context']);
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'notify']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'notify', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- a company created by the follow starts as one created at the older sign-in does ---------

    public function test_a_company_created_by_the_follow_gets_no_default_notices_while_that_switch_is_off(): void
    {
        $this->assertFalse((require config_path('notify.php'))['default_rules']['enabled'], 'NOTIFY_DEFAULT_RULES stays off by default');
        $this->assertFalse(config('notify.default_rules.enabled'));
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $this->assertSame([0, 0], $this->setUpOf(Team::where('infodot_team_uuid', self::ACME)->firstOrFail()));
    }

    public function test_a_company_created_by_the_follow_during_a_session_gets_the_default_notices_when_that_switch_is_on(): void
    {
        config(['notify.default_rules.enabled' => true]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->firstOrFail();
        $events = array_keys(app(NotifyEventCatalogue::class)->all());
        $this->assertNotEmpty($events);
        $this->assertSame([1, count($events)], $this->setUpOf($team));

        // Signed in, in their own workspace: the defaults still went to the company, switched on, and nowhere else.
        $states = app(EventEnabler::class)->states($team);
        foreach ($events as $event) {
            $this->assertSame(EventEnabler::ON, $states[$event], $event);
        }
        $this->assertSame([0, 0], $this->setUpOf($this->user->fresh()->personalTeam()));

        // Given once: a later answer, or the company's own changes, never brings them back.
        app(EventEnabler::class)->disable($team, $events[0]);
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'owner')], self::ACME);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
        $this->assertSame([1, count($events)], $this->setUpOf($team));
        $this->assertSame(EventEnabler::OFF, app(EventEnabler::class)->state($team, $events[0]));
    }

    public function test_a_company_created_at_the_central_sign_in_or_by_an_event_follows_the_same_switch(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);
        app(NotifyProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);
        $this->assertSame([0, 0], $this->setUpOf(Team::where('infodot_team_uuid', self::ACME)->firstOrFail()));

        config(['notify.default_rules.enabled' => true]);
        $events = count(app(NotifyEventCatalogue::class)->all());

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::ACME);
        $this->travel(61)->seconds();
        app(NotifyProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);
        $this->assertSame([1, $events], $this->setUpOf(Team::where('infodot_team_uuid', self::GLOBEX)->firstOrFail()));
        // The company that already existed is not handed anything afterwards.
        $this->assertSame([0, 0], $this->setUpOf(Team::where('infodot_team_uuid', self::ACME)->firstOrFail()));

        $other = '33333333-3333-4333-8333-333333333333';
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner'), $this->company(self::GLOBEX, 'Globex', 'admin'), $this->company($other, 'Initech', 'owner')], self::ACME);
        $this->deliver('member.added', $other, self::PERSON, ['role' => 'owner'])->assertOk();
        $this->assertSame([1, $events], $this->setUpOf(Team::where('infodot_team_uuid', $other)->firstOrFail()));
    }

    public function test_joining_a_company_that_already_exists_never_hands_it_default_notices(): void
    {
        config(['notify.default_rules.enabled' => true]);
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        $this->assertSame([0, 0], $this->setUpOf($team));
    }
}
