<?php

namespace Tests\Feature\Notify;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Livewire\Notify\ChannelManager;
use App\Livewire\Notify\NotificationBell;
use App\Livewire\Notify\TemplateEditor;
use App\Mail\NotifyMessage;
use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\NotifyTemplate;
use App\Models\User;
use App\Notifications\QueuedNotificationDelivered;
use App\Services\Notify\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-4: every visible control does what it says (F-01..F-09, U-01, U-02).
 */
class FunctionalCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@acme.test']);
        // Public names resolve to a public address, "internal" to a private one; no real DNS in tests.
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => str_contains($host, 'internal') ? ['10.0.0.8'] : ['93.184.216.34']));
    }

    public function test_a_webhook_channel_is_created_with_a_checked_address_and_sms_is_not_offered(): void
    {
        Livewire::actingAs($this->owner)->test(ChannelManager::class)
            ->assertDontSee('SMS')->assertDontSee('Push')
            ->set('showForm', true)
            ->set('type', 'webhook')->set('name', 'Ops hook')
            ->call('addChannel')->assertHasErrors(['url' => 'required'])
            ->set('url', 'https://hooks.internal.test/x')->call('addChannel')->assertHasErrors('url')
            ->set('url', 'http://hooks.example.com/x')->call('addChannel')->assertHasErrors('url')
            ->set('url', 'https://hooks.example.com/x')->set('secret', 'a-long-enough-secret')->call('addChannel')->assertHasNoErrors()
            ->assertSee('Ops hook added');

        $channel = NotifyChannel::withoutGlobalScopes()->where('name', 'Ops hook')->firstOrFail();
        $this->assertSame(['url' => 'https://hooks.example.com/x', 'secret' => 'a-long-enough-secret'], $channel->config);

        Livewire::actingAs($this->owner)->test(ChannelManager::class)
            ->set('type', 'sms')->set('name', 'Texts')->call('addChannel')->assertHasErrors('type');
    }

    public function test_send_test_records_whether_the_channel_works(): void
    {
        Mail::fake();
        Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
        $team = $this->owner->currentTeam;
        $email = NotifyChannel::create(['team_id' => $team->id, 'type' => 'email', 'name' => 'Mail']);
        $hook = NotifyChannel::create(['team_id' => $team->id, 'type' => 'webhook', 'name' => 'Hook', 'config' => ['url' => 'https://hooks.example.com/x']]);

        Livewire::actingAs($this->owner)->test(ChannelManager::class)
            ->call('sendTest', $email->id)->assertSee('Test sent through Mail')
            ->call('sendTest', $hook->id)->assertSee('did not go through');

        Mail::assertSent(NotifyMessage::class, fn ($m) => $m->hasTo('owner@acme.test'));
        $this->assertSame('ok', $email->fresh()->test_status);
        $this->assertSame('failed', $hook->fresh()->test_status);
    }

    public function test_a_webhook_address_can_be_changed_and_must_be_tested_again(): void
    {
        $team = $this->owner->currentTeam;
        $hook = NotifyChannel::create(['team_id' => $team->id, 'type' => 'webhook', 'name' => 'Hook', 'config' => ['url' => 'https://old.example.com/x', 'secret' => 'kept-secret-value-123'], 'test_status' => 'ok', 'last_tested_at' => now()]);

        Livewire::actingAs($this->owner)->test(ChannelManager::class)
            ->call('editChannel', $hook->id)
            ->set('url', 'https://new.example.com/y')
            ->call('saveDestination')->assertHasNoErrors();

        $hook->refresh();
        $this->assertSame(['url' => 'https://new.example.com/y', 'secret' => 'kept-secret-value-123'], $hook->config);
        $this->assertNull($hook->test_status);
    }

    public function test_a_template_is_written_by_hand_edited_switched_off_and_removed(): void
    {
        $component = Livewire::actingAs($this->owner)->test(TemplateEditor::class)
            ->set('showForm', true)
            ->set('templateName', 'Invoice overdue')->set('generatedSubject', 'Invoice {{ number }}')->set('generatedBody', 'Invoice {{ number }} is overdue.')
            ->call('saveTemplate')->assertHasNoErrors();

        $template = NotifyTemplate::withoutGlobalScopes()->where('name', 'Invoice overdue')->firstOrFail();
        $this->assertSame('Invoice {{ number }}', $template->subject);

        $component->call('editTemplate', $template->id)->assertSet('generatedBody', 'Invoice {{ number }} is overdue.')
            ->set('generatedBody', 'Invoice {{ number }} is now overdue.')->call('saveTemplate');
        $this->assertSame('Invoice {{ number }} is now overdue.', $template->fresh()->body);
        $this->assertSame(1, NotifyTemplate::withoutGlobalScopes()->count(), 'editing never adds a copy');

        $component->call('toggleTemplate', $template->id);
        $this->assertFalse($template->fresh()->is_active);

        $component->call('confirmDelete', $template->id)->call('deleteTemplate', $template->id);
        $this->assertNull(NotifyTemplate::withoutGlobalScopes()->find($template->id));
    }

    public function test_a_viewer_cannot_edit_a_template_through_a_crafted_call(): void
    {
        $template = NotifyTemplate::create(['team_id' => $this->owner->currentTeam->id, 'name' => 'T', 'body' => 'b']);
        $viewer = User::factory()->create();
        $this->owner->currentTeam->users()->attach($viewer, ['role' => 'viewer']);
        $viewer->forceFill(['current_team_id' => $this->owner->currentTeam->id])->save();

        Livewire::actingAs($viewer)->test(TemplateEditor::class)->call('editTemplate', $template->id)->assertForbidden();
    }

    public function test_an_ai_draft_that_fails_says_so_and_the_offline_draft_is_signed_by_the_company(): void
    {
        $this->owner->currentTeam->forceFill(['name' => 'Acme Ltd'])->save();

        config(['services.anthropic.key' => 'test-key']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'overloaded'], 529)]);
        Livewire::actingAs($this->owner)->test(TemplateEditor::class)
            ->set('showForm', true)->set('purpose', 'Payment failed')->call('generate')
            ->assertSet('generatedBody', '')->assertSee('The AI draft did not come back');

        config(['services.anthropic.key' => '']);
        Livewire::actingAs($this->owner)->test(TemplateEditor::class)
            ->set('purpose', 'Payment failed')->call('generate')
            ->assertSet('generatedBody', "Hi {{ name }},\n\nThis is a notification about Payment failed.\n\nRegards,\nAcme Ltd");
    }

    public function test_with_central_sign_in_the_profile_asks_for_no_local_password_and_keeps_the_infodot_address(): void
    {
        config(['dotsso.enabled' => true, 'dotsso.allow_local_login' => false]);

        $page = $this->actingAs($this->owner)->get(route('profile.show'))->assertOk();
        $page->assertSee('Open my InfoDot account')->assertSee('Your email address comes from InfoDot')
            ->assertDontSee('Update Password')->assertDontSee('Browser Sessions');

        app(UpdateUserProfileInformation::class)->update($this->owner, ['name' => 'Owner', 'email' => 'attacker@elsewhere.test']);
        $this->assertSame('owner@acme.test', $this->owner->fresh()->email);
    }

    public function test_a_bell_notice_links_to_where_it_happened(): void
    {
        $log = NotifyLog::create(['team_id' => $this->owner->currentTeam->id, 'recipient' => 'owner@acme.test', 'subject' => 'Shipped', 'body_preview' => 'Your parcel left', 'status' => 'sent']);
        $this->owner->notify(new QueuedNotificationDelivered($log));

        Livewire::actingAs($this->owner)->test(NotificationBell::class)->call('toggle')
            ->assertSeeHtml('href="'.route('dashboard').'"')->assertSee('Mark read');
    }

    public function test_the_landing_page_promises_only_what_the_product_does(): void
    {
        $this->get('/')->assertOk()->assertDontSee('SMS')->assertDontSee('optimise')->assertDontSee('whole journey');
    }
}
