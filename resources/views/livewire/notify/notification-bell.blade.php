<div class="bell-wrap" x-data @click.outside="if ($wire.open) { $wire.$set('open', false) }" @keydown.escape.window="if ($wire.open) { $wire.$set('open', false).then(() => $refs.bellButton && $refs.bellButton.focus()) }">
    <button type="button" x-ref="bellButton" wire:click="toggle" class="dh-icon-btn nf-bell-btn" title="Notifications" aria-label="{{ $this->unreadCount > 0 ? 'Notifications, '.$this->unreadCount.' unread' : 'Notifications' }}" aria-expanded="{{ $open ? 'true' : 'false' }}" aria-controls="bell-panel">
        <svg class="dh-ic" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 17V11a6 6 0 0 1 12 0v6l1.5 2h-15L6 17zM10 21h4"/></svg>
        @if($this->unreadCount > 0)
            <span class="dh-badge" aria-hidden="true">{{ $this->unreadCount > 9 ? '9+' : $this->unreadCount }}</span>
        @endif
    </button>

    @if($open)
    {{-- EA-5 (A-02): a labelled region the button controls; focus moves to its first control when it opens. --}}
    <div class="bell-panel" id="bell-panel" role="region" aria-label="Notifications" x-init="$nextTick(() => $el.querySelector('a, button')?.focus())">
        <div class="bell-head">
            <h2 class="bell-heading">Notifications</h2>
            @if($this->unreadCount > 0)
                <button type="button" wire:click="markAllAsRead" class="nf-linkbtn">Mark all read</button>
            @endif
        </div>

        @if($this->notifications->isEmpty())
            <p class="bell-empty">No notifications yet. We'll tell you here if a channel degrades or a batch fails.</p>
        @else
            <div>
                @foreach($this->notifications as $notification)
                {{-- EA-4 (F-09): each notice opens where it happened; marking it read is its own control. --}}
                <div @class(['notif-row', 'is-read' => $notification->read_at])>
                    <a class="notif-title" href="{{ $notification->data['url'] ?? route('dashboard') }}" wire:click="markAsRead('{{ $notification->id }}')">@unless($notification->read_at)<span class="visually-hidden">Unread: </span>@endunless{{ $notification->data['title'] ?? 'Notification' }}</a>
                    <div class="notif-body">{{ \Illuminate\Support\Str::limit($notification->data['message'] ?? '', 160) }}</div>
                    @unless($notification->read_at)
                    <button type="button" class="nf-linkbtn" wire:click="markAsRead('{{ $notification->id }}')">Mark read<span class="visually-hidden"> {{ $notification->data['title'] ?? '' }}</span></button>
                    @endunless
                </div>
                @endforeach
            </div>
        @endif
    </div>
    @endif
</div>
