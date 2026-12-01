<div>
    <div class="card-head">
        <h2 class="nf-h2">Channels</h2>
        @can('create', [\App\Models\NotifyChannel::class, auth()->user()->currentTeam])
        <button type="button" wire:click="$toggle('showForm')" class="dot-btn dot-btn-ghost">
            {{ $showForm ? 'Cancel' : '+ Add Channel' }}
        </button>
        @endcan
    </div>

    <div class="ca-notice" role="status" aria-live="polite">{{ $notice }}</div>

    @if($showForm)
    <form wire:submit="addChannel" class="nf-form">
        <div class="form-grid form-grid-3">
            <div>
                <label class="nf-label" for="channel-type">Type</label>
                <select id="channel-type" wire:model.live="type" class="dot-input" @error('type') aria-invalid="true" @enderror>
                    @foreach(\App\Livewire\Notify\ChannelManager::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @error('type')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="nf-label" for="channel-name">Name</label>
                <input id="channel-name" wire:model="name" type="text" placeholder="Primary Email" class="dot-input" @error('name') aria-invalid="true" @enderror />
                @error('name')<p class="nf-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="dot-btn dot-btn-primary btn-tall" wire:loading.attr="disabled" wire:target="addChannel">Add</button>
            @if(in_array($type, ['webhook', 'slack'], true))
                <div class="form-span">
                    <label class="nf-label" for="channel-url">{{ $type === 'slack' ? 'Slack incoming-webhook address' : 'Address Dot.Notify posts to' }}</label>
                    <input id="channel-url" wire:model="url" type="url" inputmode="url" autocomplete="off" placeholder="https://" class="dot-input" aria-describedby="channel-url-help" @error('url') aria-invalid="true" @enderror />
                    <p class="nf-help" id="channel-url-help">An https address on the public internet. It is stored encrypted and not shown again.</p>
                    @error('url')<p class="nf-error">{{ $message }}</p>@enderror
                </div>
                @if($type === 'webhook')
                <div class="form-span">
                    <label class="nf-label" for="channel-secret">Signing secret (optional)</label>
                    <input id="channel-secret" wire:model="secret" type="password" autocomplete="new-password" class="dot-input" aria-describedby="channel-secret-help" @error('secret') aria-invalid="true" @enderror />
                    <p class="nf-help" id="channel-secret-help">With a secret, each post carries X-Dot-Timestamp and an X-Dot-Signature your system can check. At least 16 characters.</p>
                    @error('secret')<p class="nf-error">{{ $message }}</p>@enderror
                </div>
                @endif
            @endif
        </div>
    </form>
    @endif

    @if($this->channels->isEmpty())
        <p class="nf-empty">No channels configured yet.</p>
    @else
        <div class="nf-rows">
            @foreach($this->channels as $channel)
            @php $sent = $this->sentByChannel[$channel->id] ?? null; @endphp
            <div class="dot-row">
                <div class="dot-row-main nf-row-lead">
                    <x-icon :name="$channel->type" class="nf-row-icon" />
                    <div>
                        <div class="row-break nf-row-title">{{ $channel->name }}</div>
                        <div class="nf-row-meta">
                            {{ $channel->type === 'sms' ? 'SMS' : ucfirst(str_replace('_', '-', $channel->type)) }}.
                            @if($sent)
                                {{ $sent['count'] }} sent, the last <time datetime="{{ $sent['last']->toIso8601String() }}" title="{{ $sent['last']->format('j M Y H:i') }}">{{ $sent['last']->diffForHumans() }}</time>.
                            @else
                                Nothing sent through it yet.
                            @endif
                            @if(in_array($channel->type, ['sms', 'push'], true))
                                No {{ $channel->type === 'sms' ? 'SMS' : 'push' }} provider is set up, so it cannot send.
                            @elseif(in_array($channel->type, ['webhook', 'slack'], true) && blank($channel->config['url'] ?? $channel->config['webhook_url'] ?? null))
                                It has no address yet, so it cannot send.
                            @endif
                            @if($channel->test_status === 'failed')
                                Its last test failed{{ $channel->last_tested_at ? ' '.$channel->last_tested_at->diffForHumans() : '' }}.
                            @elseif($channel->test_status === 'ok' && $channel->last_tested_at)
                                Tested and working {{ $channel->last_tested_at->diffForHumans() }}.
                            @endif
                        </div>
                    </div>
                </div>
                @if($confirmingDeleteId === $channel->id)
                <div class="nf-confirm" role="alertdialog" aria-label="Remove {{ $channel->name }}?">
                    <p class="nf-confirm-text">Remove {{ $channel->name }}? Rules that use it will stop sending. Keeping it changes nothing.</p>
                    <div class="dot-row-actions">
                        <button type="button" wire:click="cancelDelete" class="dot-btn dot-btn-ghost dot-btn-small" x-init="$el.focus()">Keep it</button>
                        <button type="button" wire:click="deleteChannel({{ $channel->id }})" class="row-action" aria-label="Confirm removing {{ $channel->name }}">Remove</button>
                    </div>
                </div>
                @else
                <div class="dot-row-actions">
                    <x-status :kind="$channel->is_active ? 'on' : 'off'" :label="$channel->is_active ? 'Active' : 'Inactive'" />
                    @can('update', $channel)
                    @unless(in_array($channel->type, ['sms', 'push'], true))
                    <button type="button" wire:click="sendTest({{ $channel->id }})" class="dot-btn dot-btn-ghost dot-btn-small" wire:loading.attr="disabled" wire:target="sendTest({{ $channel->id }})" aria-label="Send a test through {{ $channel->name }}">Send test</button>
                    @endunless
                    @if(in_array($channel->type, ['webhook', 'slack'], true))
                    <button type="button" wire:click="editChannel({{ $channel->id }})" class="dot-btn dot-btn-ghost dot-btn-small" aria-label="Change the address of {{ $channel->name }}">Change address</button>
                    @endif
                    <button type="button" wire:click="toggleChannel({{ $channel->id }})" class="dot-btn dot-btn-ghost dot-btn-small" aria-label="Toggle {{ $channel->name }}">Toggle</button>
                    @endcan
                    @can('delete', $channel)
                    <button type="button" wire:click="confirmDelete({{ $channel->id }})" class="row-action" aria-label="Remove {{ $channel->name }}">Remove</button>
                    @endcan
                </div>
                @endif
            </div>
            @if($editingId === $channel->id)
            <form wire:submit="saveDestination" class="nf-form nf-inline-form">
                <div class="form-grid form-grid-2">
                    <div class="form-span">
                        <label class="nf-label" for="edit-url-{{ $channel->id }}">New address for {{ $channel->name }}</label>
                        <input id="edit-url-{{ $channel->id }}" wire:model="url" type="url" inputmode="url" autocomplete="off" placeholder="https://" class="dot-input" x-init="$el.focus()" @error('url') aria-invalid="true" @enderror />
                        @error('url')<p class="nf-error">{{ $message }}</p>@enderror
                    </div>
                    @if($channel->type === 'webhook')
                    <div class="form-span">
                        <label class="nf-label" for="edit-secret-{{ $channel->id }}">New signing secret (blank keeps the current one)</label>
                        <input id="edit-secret-{{ $channel->id }}" wire:model="secret" type="password" autocomplete="new-password" class="dot-input" @error('secret') aria-invalid="true" @enderror />
                        @error('secret')<p class="nf-error">{{ $message }}</p>@enderror
                    </div>
                    @endif
                    <div class="dot-row-actions">
                        <button type="button" wire:click="cancelEdit" class="dot-btn dot-btn-ghost dot-btn-small">Cancel</button>
                        <button type="submit" class="dot-btn dot-btn-primary dot-btn-small" wire:loading.attr="disabled" wire:target="saveDestination">Save address</button>
                    </div>
                </div>
            </form>
            @endif
            @endforeach
        </div>
    @endif
</div>
