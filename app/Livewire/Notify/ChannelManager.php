<?php

namespace App\Livewire\Notify;

use App\Models\NotifyChannel;
use App\Models\NotifyLog;
use App\Models\Team;
use App\Services\Notify\UnsafeUrl;
use App\Services\Notify\UrlGuard;
use App\Services\NotifyDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ChannelManager extends Component
{
    public bool $showForm = false;

    public string $type = 'email';

    public string $name = '';

    /** EA-4 (F-01): where a webhook or Slack channel sends. Never shown back once saved (it can be the secret itself). */
    public string $url = '';

    /** EA-4: optional signing secret for a webhook channel (blank keeps the saved one). */
    public string $secret = '';

    /** The channel whose destination is being changed, or null when adding. */
    public ?int $editingId = null;

    /** Said after a test or a save, for screen readers and sighted users alike. */
    public string $notice = '';

    /** Channel types that can really send. SMS and push have no provider (F-02), so they are not offered. */
    public const TYPES = ['email' => 'Email', 'webhook' => 'Webhook', 'slack' => 'Slack', 'in_app' => 'In-app'];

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
     * No explicit team_id filter needed: NotifyChannel's HasTeamScope
     * trait applies it automatically to every query against this model.
     */
    #[Computed]
    public function channels()
    {
        return NotifyChannel::with('team')->orderBy('type')->get();
    }

    /**
     * What each channel has really handed over, from the log: how many messages
     * it accepted and when the last one was. A channel missing from this list has
     * never sent anything, and the page says so. NotifyLog's HasTeamScope keeps it
     * to the current team.
     *
     * @return array<int, array{count: int, last: Carbon}>
     */
    #[Computed]
    public function sentByChannel(): array
    {
        return NotifyLog::query()
            ->where('status', 'sent')
            ->whereNotNull('channel_id')
            ->whereNotNull('sent_at')
            ->selectRaw('channel_id, count(*) as sent_count, max(sent_at) as last_sent_at')
            ->groupBy('channel_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->channel_id => [
                'count' => (int) $row->getAttribute('sent_count'),
                'last' => Carbon::parse($row->getAttribute('last_sent_at')),
            ]])
            ->all();
    }

    public function addChannel(): void
    {
        // This is a wire:click-reachable action on an already-loaded page
        // (embedded in the dashboard), so we can't redirect mid-action if
        // the team disappeared after render — abort instead, matching the
        // ecosystem's "No active team selected." convention.
        $team = $this->resolveCurrentTeam();

        if (! $team) {
            abort(403, 'No active team selected.');
        }

        Gate::authorize('create', [NotifyChannel::class, $team]);

        $this->validate([
            'type' => 'required|in:'.implode(',', array_keys(self::TYPES)),
            'name' => 'required|string|max:100',
        ] + $this->destinationRules($this->type, required: true));

        NotifyChannel::create([
            'team_id' => $team->id,
            'type' => $this->type,
            'name' => $this->name,
            'config' => $this->destinationConfig($this->type, []),
        ]);

        $this->notice = "{$this->name} added. Send a test to check it.";
        $this->reset(['type', 'name', 'url', 'secret', 'showForm']);
        unset($this->channels);
    }

    /** EA-4 (F-01): change where an existing webhook or Slack channel sends. */
    public function editChannel(int $id): void
    {
        $channel = NotifyChannel::findOrFail($id);
        Gate::authorize('update', $channel);
        abort_unless(in_array($channel->type, ['webhook', 'slack'], true), 404);

        $this->editingId = $channel->id;
        $this->reset(['url', 'secret']);
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->reset(['url', 'secret']);
        $this->resetValidation();
    }

    public function saveDestination(): void
    {
        $channel = NotifyChannel::findOrFail((int) $this->editingId);
        Gate::authorize('update', $channel);

        $this->validate($this->destinationRules($channel->type, required: true));

        $channel->update([
            'config' => $this->destinationConfig($channel->type, (array) $channel->config),
            // A new destination has not been tested.
            'test_status' => null,
            'last_tested_at' => null,
        ]);

        $this->notice = "{$channel->name} now sends to its new address. Send a test to check it.";
        $this->cancelEdit();
        unset($this->channels);
    }

    /**
     * EA-4 (F-06): send one real test message through the channel and record the outcome. Email and in-app go to the
     * person who pressed the button; a webhook or Slack channel gets a clearly marked test. At most 5 a minute.
     */
    public function sendTest(int $id): void
    {
        $channel = NotifyChannel::findOrFail($id);
        Gate::authorize('update', $channel);

        $key = 'notify-channel-test:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->notice = 'Too many tests in a minute. Try again shortly.';

            return;
        }
        RateLimiter::hit($key, 60);

        $user = Auth::user();
        $log = NotifyLog::create([
            'team_id' => $channel->team_id,
            'channel_id' => $channel->id,
            'recipient' => in_array($channel->type, ['email', 'in_app'], true) ? $user->email : $channel->name,
            'subject' => 'Test from Dot.Notify',
            'body_preview' => "This is a test of the \"{$channel->name}\" channel, sent by {$user->name}. If you can read it, the channel works.",
            // A test is about the channel, not a preference: it is not suppressed by opt-outs.
            'notification_type' => 'security',
            'event' => 'notify.channel_test',
            'status' => 'queued',
        ]);

        app(NotifyDispatcher::class)->dispatch($log);
        $log->refresh();

        $ok = $log->status === 'sent';
        $channel->update(['test_status' => $ok ? 'ok' : 'failed', 'last_tested_at' => now()]);

        $this->notice = $ok
            ? "Test sent through {$channel->name}."
            : "The test through {$channel->name} did not go through: ".($log->failure_reason ?? $log->last_error ?? 'it will be retried').'.';
        unset($this->channels);
    }

    /** @return array<string, mixed> */
    private function destinationRules(string $type, bool $required): array
    {
        if (! in_array($type, ['webhook', 'slack'], true)) {
            return [];
        }

        return [
            'url' => [$required ? 'required' : 'nullable', 'string', 'max:2048', 'starts_with:https://', function (string $attribute, mixed $value, \Closure $fail) {
                try {
                    app(UrlGuard::class)->assertSafe((string) $value);
                } catch (UnsafeUrl $e) {
                    $fail('That address cannot be used: '.$e->getMessage());
                }
            }],
            'secret' => ['nullable', 'string', 'min:16', 'max:200'],
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>|null
     */
    private function destinationConfig(string $type, array $current): ?array
    {
        return match ($type) {
            'webhook' => array_filter(['url' => trim($this->url), 'secret' => $this->secret !== '' ? $this->secret : ($current['secret'] ?? null)]),
            'slack' => ['webhook_url' => trim($this->url)],
            default => $current ?: null,
        };
    }

    public function toggleChannel(int $id): void
    {
        $channel = NotifyChannel::findOrFail($id);
        Gate::authorize('update', $channel);
        $channel->update(['is_active' => ! $channel->is_active]);
        unset($this->channels);
    }

    public ?int $confirmingDeleteId = null;

    public function confirmDelete(int $id): void
    {
        $channel = NotifyChannel::findOrFail($id);
        Gate::authorize('delete', $channel);
        $this->confirmingDeleteId = $channel->id;
    }

    public function cancelDelete(): void
    {
        $this->confirmingDeleteId = null;
    }

    public function deleteChannel(int $id): void
    {
        $this->confirmingDeleteId = null;
        $channel = NotifyChannel::findOrFail($id);
        Gate::authorize('delete', $channel);
        $channel->delete();
        unset($this->channels);
    }

    public function render()
    {
        return view('livewire.notify.channel-manager');
    }
}
