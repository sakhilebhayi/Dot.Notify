<?php

namespace Tests\Feature\Notify;

use App\Livewire\Notify\TemplateEditor;
use App\Models\NotifyTemplate;
use App\Models\User;
use App\Services\Notify\NotifyEventCatalogue;
use App\Support\StarterMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StarterMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_starter_belongs_to_a_catalogued_event_and_uses_only_its_values(): void
    {
        $catalogue = app(NotifyEventCatalogue::class);
        $this->assertGreaterThanOrEqual(10, count(StarterMessages::all()));

        foreach (StarterMessages::all() as $key => $starter) {
            $event = $catalogue->find($starter['event'], $starter['platform']);
            $this->assertNotNull($event, $key.': '.$starter['event'].' is not a catalogued event of '.$starter['platform']);

            $used = StarterMessages::slots($starter['subject'].' '.$starter['body']);
            $this->assertNotEmpty($used, $key);
            $this->assertSame([], array_values(array_diff($used, $catalogue->allowedKeys($starter['event']))), $key.': uses a value the event does not carry');
            $this->assertContains('url', $used, $key.': every starter links back to the record');

            $this->assertLessThanOrEqual(200, mb_strlen($starter['subject']), $key);
            $this->assertLessThanOrEqual(100, mb_strlen($starter['name']), $key);
            $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', $starter['subject'].' '.$starter['body'], $key);
        }
    }

    public function test_a_starter_renders_with_no_slot_left_over(): void
    {
        $catalogue = app(NotifyEventCatalogue::class);

        foreach (StarterMessages::all() as $key => $starter) {
            $vars = array_fill_keys($catalogue->allowedKeys($starter['event']), 'X');
            $template = new NotifyTemplate(['subject' => $starter['subject'], 'body' => $starter['body']]);

            $this->assertStringNotContainsString('{{', $template->render($vars, true), $key);
        }
    }

    public function test_choosing_a_starter_fills_the_form_and_saves_nothing_until_saved(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $starter = StarterMessages::find('leave-to-approve');

        $component = Livewire::actingAs($user)->test(TemplateEditor::class)
            ->set('showForm', true)
            ->assertSee('Start from a starter message')
            ->call('useStarter', 'leave-to-approve')
            ->assertSet('templateName', $starter['name'])
            ->assertSet('generatedSubject', $starter['subject'])
            ->assertSet('generatedBody', $starter['body'])
            ->assertSet('channelType', 'email')
            ->assertSet('showForm', true)
            ->assertSee('leave.requested');

        $this->assertSame(0, NotifyTemplate::withoutGlobalScopes()->count());

        $component->call('saveTemplate')->assertHasNoErrors();
        $this->assertDatabaseHas('notify_templates', ['team_id' => $user->currentTeam->id, 'name' => $starter['name'], 'subject' => $starter['subject']]);
    }

    public function test_someone_who_cannot_create_templates_cannot_use_a_starter(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $viewer = User::factory()->create();
        $owner->currentTeam->users()->attach($viewer, ['role' => 'viewer']);
        $viewer->switchTeam($owner->currentTeam);

        Livewire::actingAs($viewer->fresh())->test(TemplateEditor::class)->call('useStarter', 'task-reminder')->assertForbidden();
    }

    public function test_an_unknown_starter_changes_nothing(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(TemplateEditor::class)->call('useStarter', 'castle')->assertSet('templateName', '')->assertSet('showForm', false);
    }
}
