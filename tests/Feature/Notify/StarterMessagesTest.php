<?php

namespace Tests\Feature\Notify;

use App\Livewire\Notify\RuleManager;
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

    public function test_the_starters_are_one_click_from_the_templates_card(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(TemplateEditor::class)
            ->assertSee('Starter messages ('.count(StarterMessages::all()).')')
            ->assertSee('start from one of the '.count(StarterMessages::all()).' starter messages')
            ->call('openStarters')
            ->assertSet('showForm', true)
            ->assertSet('showStarters', true)
            ->assertSeeHtml('<details class="nf-form nf-starters" open>')
            ->call('cancelForm')->set('showForm', true)
            ->assertSeeHtml('<details class="nf-form nf-starters" >');
    }

    public function test_a_saved_starter_keeps_its_event_and_the_rule_form_fills_it_in(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(TemplateEditor::class)
            ->call('useStarter', 'task-reminder')->set('templateName', 'Task reminder (T7)')->call('saveTemplate')->assertHasNoErrors();

        $template = NotifyTemplate::where('name', 'Task reminder (T7)')->firstOrFail();
        $this->assertSame('task.due_soon', $template->trigger_event);

        Livewire::actingAs($user)->test(RuleManager::class)
            ->set('showForm', true)
            ->set('templateId', (string) $template->id)
            ->assertSet('triggerEvent', 'task.due_soon')
            ->set('triggerEvent', 'custom.thing')
            ->set('templateId', '')
            ->set('templateId', (string) $template->id)
            ->assertSet('triggerEvent', 'custom.thing');
    }

    public function test_a_template_written_by_hand_has_no_event_and_the_rule_form_offers_the_catalogue(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($user)->test(TemplateEditor::class)
            ->set('showForm', true)->set('templateName', 'Hand made')->set('generatedBody', 'Hello {{ name }}')->call('saveTemplate')->assertHasNoErrors();
        $this->assertNull(NotifyTemplate::where('name', 'Hand made')->firstOrFail()->trigger_event);

        Livewire::actingAs($user)->test(RuleManager::class)
            ->set('showForm', true)
            ->assertSeeHtml('list="rule-event-options"')
            ->assertSeeHtml('<option value="task.due_soon">');
    }
}
