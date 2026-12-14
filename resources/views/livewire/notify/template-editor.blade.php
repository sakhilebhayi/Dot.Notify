<div>
    <div class="card-head">
        <h2 class="nf-h2">Templates</h2>
        @can('create', [\App\Models\NotifyTemplate::class, auth()->user()->currentTeam])
        <div class="dot-row-actions">
            @unless($showForm)
            <button type="button" wire:click="openStarters" class="dot-btn dot-btn-ghost">Starter messages ({{ count(\App\Support\StarterMessages::all()) }})</button>
            @endunless
            <button type="button" wire:click="{{ $showForm ? 'cancelForm' : '$set(\'showForm\', true)' }}" class="dot-btn dot-btn-ghost">
                {{ $showForm ? 'Cancel' : '+ New template' }}
            </button>
        </div>
        @endcan
    </div>

    <div class="ca-notice" role="status" aria-live="polite">{{ $notice }}</div>

    @if($showForm && $editingId === null)
    @php($catalogue = app(\App\Services\Notify\NotifyEventCatalogue::class))
    <details class="nf-form nf-starters" {{ $showStarters ? 'open' : '' }}>
        <summary class="nf-label">Start from a starter message ({{ count(\App\Support\StarterMessages::all()) }})</summary>
        <p class="nf-help">Written for events the Dot platforms send, using only the values each event carries. Choosing one fills the form below; nothing is saved until you save.</p>
        <div class="nf-rows">
            @foreach(\App\Support\StarterMessages::all() as $key => $starter)
            <div class="dot-row">
                <div class="dot-row-main">
                    <div class="row-break nf-row-title">{{ $starter['name'] }}</div>
                    <div class="nf-row-meta">Sent on: {{ $catalogue->find($starter['event'], $starter['platform'])['label'] ?? $starter['event'] }} <code>{{ $starter['event'] }}</code></div>
                </div>
                <div class="dot-row-actions">
                    <button type="button" wire:click="useStarter('{{ $key }}')" class="dot-btn dot-btn-ghost dot-btn-small">Use this<span class="sr-only"> starter: {{ $starter['name'] }}</span></button>
                </div>
            </div>
            @endforeach
        </div>
    </details>
    @endif

    @if($showForm)
    <form wire:submit="saveTemplate" class="nf-form">
        {{-- EA-4 (F-04): write it, or ask for an AI first draft; either way the text can be changed before saving. --}}
        @if($editingId === null)
        <div class="form-grid form-grid-2">
            <div>
                <label class="nf-label" for="template-purpose">AI first draft (optional): what is it for?</label>
                <input id="template-purpose" wire:model="purpose" type="text" placeholder="Payment failed" class="dot-input" @error('purpose') aria-invalid="true" @enderror />
                @error('purpose')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <div class="nf-form-end">
                <button type="button" wire:click="generate" class="dot-btn dot-btn-ghost btn-tall" wire:loading.attr="disabled" wire:target="generate">
                    <x-icon name="draft" />
                    <span wire:loading.remove wire:target="generate">Draft with AI</span>
                    <span wire:loading wire:target="generate" role="status">Drafting…</span>
                </button>
            </div>
            @if($aiError)
                <p class="nf-error form-span" role="alert">{{ $aiError }}</p>
            @endif
        </div>
        @endif

        <div class="form-grid form-grid-2">
            <div>
                <label class="nf-label" for="template-name">Name</label>
                <input id="template-name" wire:model="templateName" type="text" class="dot-input" placeholder="Payment failed" @error('templateName') aria-invalid="true" @enderror />
                @error('templateName')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="nf-label" for="template-channel">Sent by</label>
                <select id="template-channel" wire:model="channelType" class="dot-input">
                    <option value="email">Email</option>
                    <option value="slack">Slack</option>
                    <option value="webhook">Webhook</option>
                    <option value="in_app">In-app</option>
                </select>
            </div>
            <div class="form-span">
                <label class="nf-label" for="template-subject">Subject</label>
                <input id="template-subject" wire:model="generatedSubject" type="text" class="dot-input" placeholder="Payment failed for @{{ invoice }}" @error('generatedSubject') aria-invalid="true" @enderror />
                @error('generatedSubject')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <div class="form-span">
                <label class="nf-label" for="template-body">Message</label>
                <textarea id="template-body" wire:model="generatedBody" rows="6" class="dot-input" aria-describedby="template-body-help" @error('generatedBody') aria-invalid="true" @enderror></textarea>
                <p class="nf-help" id="template-body-help">Write @{{ name }} where a value from the event goes. Values are shown as text; links are only made clickable when they start with https://.</p>
                @error('generatedBody')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <div class="form-span">
                <button type="submit" class="dot-btn dot-btn-primary btn-tall" wire:loading.attr="disabled" wire:target="saveTemplate">{{ $editingId ? 'Save changes' : 'Save template' }}</button>
            </div>
        </div>
    </form>
    @endif

    @if($this->templates->isEmpty())
        <p class="nf-empty">No templates yet.@can('create', [\App\Models\NotifyTemplate::class, auth()->user()->currentTeam]) Write one, start from one of the {{ count(\App\Support\StarterMessages::all()) }} starter messages, or let AI draft the first version.@endcan</p>
    @else
        <div class="nf-rows">
            @foreach($this->templates as $tpl)
            <div class="dot-row">
                <div class="dot-row-main">
                    <div class="row-break nf-row-title">{{ $tpl->name }}</div>
                    <div class="nf-row-meta">{{ ucfirst(str_replace('_', '-', $tpl->channel_type ?? 'any')) }}, updated {{ $tpl->updated_at->diffForHumans() }}</div>
                </div>
                @if($confirmingDeleteId === $tpl->id)
                <div class="nf-confirm" role="alertdialog" aria-label="Remove {{ $tpl->name }}?">
                    <p class="nf-confirm-text">Remove {{ $tpl->name }}? Rules that use it will stop sending. Keeping it changes nothing.</p>
                    <div class="dot-row-actions">
                        <button type="button" wire:click="cancelDelete" class="dot-btn dot-btn-ghost dot-btn-small" x-init="$el.focus()">Keep it</button>
                        <button type="button" wire:click="deleteTemplate({{ $tpl->id }})" class="row-action" aria-label="Confirm removing {{ $tpl->name }}">Remove</button>
                    </div>
                </div>
                @else
                <div class="dot-row-actions">
                    <x-nf.switch :on="$tpl->is_active" :label="$tpl->name.' is switched on'" :action="'toggleTemplate('.$tpl->id.')'" :can="auth()->user()->can('update', $tpl)" />
                    @can('update', $tpl)
                    <button type="button" wire:click="editTemplate({{ $tpl->id }})" class="dot-btn dot-btn-ghost dot-btn-small" aria-label="Edit {{ $tpl->name }}">Edit</button>
                    @endcan
                    @can('delete', $tpl)
                    <button type="button" wire:click="confirmDelete({{ $tpl->id }})" class="row-action" aria-label="Remove {{ $tpl->name }}">Remove</button>
                    @endcan
                </div>
                @endif
            </div>
            @endforeach
        </div>
    @endif
</div>
