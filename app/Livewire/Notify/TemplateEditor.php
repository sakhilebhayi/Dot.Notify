<?php

namespace App\Livewire\Notify;

use App\Models\NotifyTemplate;
use App\Models\Team;
use App\Services\AiNotifyService;
use App\Support\StarterMessages;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

class TemplateEditor extends Component
{
    public bool $showForm = false;

    public string $templateName = '';

    public string $purpose = '';

    public string $channelType = 'email';

    public string $generatedBody = '';

    public string $generatedSubject = '';

    /** EA-4 (F-04): the template being edited, or null for a new one. */
    public ?int $editingId = null;

    public ?int $confirmingDeleteId = null;

    /** EA-4 (F-05): why the AI draft did not come back, shown to the person who asked. */
    public string $aiError = '';

    public string $notice = '';

    /** T7: the starter list is open (from the card's "Starter messages" button), not folded behind the form. */
    public bool $showStarters = false;

    /** T7: the event the chosen starter was written for, kept on the new template so the rule form can fill it in. */
    public string $starterEvent = '';

    /**
     * currentTeam is null for a user with no team (e.g. a freshly
     * registered user who hasn't created/joined one, or one removed from
     * their last team) — see NotifyDashboardTest's no-team coverage and
     * the platform-loop pass notes in wiki.md.
     */
    private function resolveCurrentTeam(): ?Team
    {
        return Auth::user()?->currentTeam;
    }

    /**
     * No explicit team_id filter needed: NotifyTemplate's HasTeamScope
     * trait applies it automatically to every query against this model.
     */
    #[Computed]
    public function templates()
    {
        return NotifyTemplate::orderByDesc('created_at')->get();
    }

    public function generate(): void
    {
        // The generator costs an AI call and only ever feeds saveTemplate(), which is
        // owner/admin only. Authorize it the same way so a read-only member (viewer
        // or editor) cannot spend it from a crafted Livewire call.
        $team = $this->resolveCurrentTeam();

        if (! $team) {
            abort(403, 'No active team selected.');
        }

        Gate::authorize('create', [NotifyTemplate::class, $team]);

        $this->validate([
            'purpose' => 'required|string|max:200',
            'channelType' => 'required|string|in:email,in_app,slack,webhook',
        ]);

        // EA-8 (S-02): each draft costs an AI call, so one person gets ten an hour.
        $limit = 'notify-ai-draft:'.Auth::id();

        if (RateLimiter::tooManyAttempts($limit, 10)) {
            $this->aiError = 'You have asked for a lot of drafts. Try again in a little while, or write the template yourself.';

            return;
        }

        RateLimiter::hit($limit, 3600);

        $this->aiError = '';
        $result = app(AiNotifyService::class)->generateTemplate($this->purpose, $this->channelType, $team->name);

        if ($result === null) {
            $this->aiError = 'The AI draft did not come back. Write the template yourself, or try again in a minute.';

            return;
        }

        $this->generatedSubject = $result['subject'];
        $this->generatedBody = $result['body'];
    }

    public function saveTemplate(): void
    {
        // Wire:click-reachable action on an already-loaded page (embedded
        // in the dashboard) — abort rather than redirect if the team
        // disappeared after render, matching the ecosystem's
        // "No active team selected." convention.
        $team = $this->resolveCurrentTeam();

        if (! $team) {
            abort(403, 'No active team selected.');
        }

        Gate::authorize('create', [NotifyTemplate::class, $team]);

        $this->validate([
            'templateName' => 'required|string|max:100',
            'generatedSubject' => 'nullable|string|max:200',
            'generatedBody' => 'required|string|max:5000',
            'channelType' => 'required|in:email,webhook,slack,in_app',
        ], [], ['generatedBody' => 'message', 'generatedSubject' => 'subject']);

        $values = [
            'name' => $this->templateName,
            'subject' => $this->generatedSubject !== '' ? $this->generatedSubject : null,
            'body' => $this->generatedBody,
            'channel_type' => $this->channelType,
        ];

        if ($this->editingId !== null) {
            $template = NotifyTemplate::findOrFail($this->editingId);
            Gate::authorize('update', $template);
            $template->update($values);
            $this->notice = "{$template->name} saved.";
        } else {
            NotifyTemplate::create($values + ['team_id' => $team->id, 'trigger_event' => $this->starterEvent !== '' ? $this->starterEvent : null]);
            $this->notice = "{$this->templateName} added.";
        }

        $this->reset(['templateName', 'purpose', 'generatedBody', 'generatedSubject', 'showForm', 'editingId', 'aiError', 'showStarters', 'starterEvent']);
        unset($this->templates);
    }

    /** T7: open the form with the starter list showing, one click from the Templates card. */
    public function openStarters(): void
    {
        $team = $this->resolveCurrentTeam();

        if (! $team) {
            abort(403, 'No active team selected.');
        }

        Gate::authorize('create', [NotifyTemplate::class, $team]);

        $this->reset(['templateName', 'purpose', 'generatedBody', 'generatedSubject', 'editingId', 'aiError', 'starterEvent']);
        $this->resetValidation();
        $this->showForm = true;
        $this->showStarters = true;
    }

    /**
     * T6: fill the form with a starter message. Nothing is saved until the person saves; the starter's event is named so
     * the rule that sends it can be set to that event.
     */
    public function useStarter(string $key): void
    {
        $team = $this->resolveCurrentTeam();

        if (! $team) {
            abort(403, 'No active team selected.');
        }

        Gate::authorize('create', [NotifyTemplate::class, $team]);

        $starter = StarterMessages::find($key);
        if ($starter === null) {
            return;
        }

        $this->editingId = null;
        $this->templateName = $starter['name'];
        $this->generatedSubject = $starter['subject'];
        $this->generatedBody = $starter['body'];
        $this->channelType = 'email';
        $this->starterEvent = $starter['event'];
        $this->showForm = true;
        $this->showStarters = false;
        $this->aiError = '';
        $this->resetValidation();
        $this->notice = "{$starter['name']} is in the form. Change anything, then save; a rule that uses it fills in the trigger event {$starter['event']}.";
        $this->js("requestAnimationFrame(() => { const f = document.getElementById('template-name'); if (f) { f.scrollIntoView({block: 'center'}); f.focus(); } })");
    }

    /** EA-4 (F-04): open a saved template in the same form. */
    public function editTemplate(int $id): void
    {
        $template = NotifyTemplate::findOrFail($id);
        Gate::authorize('update', $template);

        $this->editingId = $template->id;
        $this->templateName = $template->name;
        $this->generatedSubject = (string) $template->subject;
        $this->generatedBody = (string) $template->body;
        $this->channelType = in_array($template->channel_type, ['email', 'webhook', 'slack', 'in_app'], true) ? $template->channel_type : 'email';
        $this->showForm = true;
        $this->resetValidation();
        // EA-5 (U-05): take the person to the form they just opened.
        $this->js("requestAnimationFrame(() => { const f = document.getElementById('template-name'); if (f) { f.scrollIntoView({block: 'center'}); f.focus(); } })");
    }

    public function cancelForm(): void
    {
        $this->reset(['templateName', 'purpose', 'generatedBody', 'generatedSubject', 'showForm', 'editingId', 'aiError', 'showStarters', 'starterEvent']);
        $this->resetValidation();
    }

    public function toggleTemplate(int $id): void
    {
        $template = NotifyTemplate::findOrFail($id);
        Gate::authorize('update', $template);
        $template->update(['is_active' => ! $template->is_active]);
        $this->notice = $template->is_active ? "{$template->name} is on." : "{$template->name} is off: rules that use it stop sending.";
        unset($this->templates);
    }

    public function confirmDelete(int $id): void
    {
        $template = NotifyTemplate::findOrFail($id);
        Gate::authorize('delete', $template);
        $this->confirmingDeleteId = $template->id;
    }

    public function cancelDelete(): void
    {
        $this->confirmingDeleteId = null;
    }

    public function deleteTemplate(int $id): void
    {
        $this->confirmingDeleteId = null;
        $template = NotifyTemplate::findOrFail($id);
        Gate::authorize('delete', $template);
        $name = $template->name;
        $template->delete();
        $this->notice = "{$name} removed.";
        unset($this->templates);
    }

    public function render()
    {
        return view('livewire.notify.template-editor');
    }
}
