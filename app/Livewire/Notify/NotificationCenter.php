<?php

namespace App\Livewire\Notify;

use App\Models\NotifyLog;
use App\Services\Notify\Redactor;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @property-read Collection<int, NotifyLog> $logs
 */
class NotificationCenter extends Component
{
    public string $filterStatus = '';

    public string $search = '';

    /**
     * The message shown on the slip (?log=ID). Honoured when it is one of the rows on show, or (R-52: a header-search result
     * can be older than the 20 newest), with no filter on, when it is another message of THIS company, looked up with an explicit team_id;
     * anything else falls back to the default (newest failed, else newest).
     */
    #[Url(as: 'log', history: false)]
    public ?int $selected = null;

    /**
     * No explicit team_id filter needed: NotifyLog's HasTeamScope trait
     * applies it automatically to every query against this model.
     */
    #[Computed]
    public function logs()
    {
        return NotifyLog::query()
            ->with(['channel', 'rule'])
            ->when($this->filterStatus, fn ($q) => $q->where('status', $this->filterStatus))
            ->when($this->search, fn ($q) => $q->where(function ($q) {
                // EA-6 (P-04): % and _ typed by a person are literal characters, not wildcards.
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->search).'%';
                $q->whereRaw("recipient like ? escape '!'", [$term])
                    ->orWhereRaw("subject like ? escape '!'", [$term]);
            }))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }

    #[Computed]
    public function selectedLog(): ?NotifyLog
    {
        $logs = $this->logs;

        return ($this->selected !== null ? ($logs->firstWhere('id', $this->selected) ?? $this->olderOfThisCompany($this->selected)) : null)
            ?? $logs->first(fn (NotifyLog $log) => $log->hasFailed())
            ?? $logs->first();
    }

    private function olderOfThisCompany(int $id): ?NotifyLog
    {
        // With a filter on, a message the filter hides is not shown (the slip follows what the list shows).
        if ($this->filterStatus !== '' || $this->search !== '') {
            return null;
        }

        $team = auth()->user()?->currentTeam;

        return $team === null ? null : NotifyLog::query()->with(['channel', 'rule'])->where('team_id', $team->id)->find($id);
    }

    public function select(int $id): void
    {
        $this->selected = $this->logs->contains('id', $id) ? $id : null;
        unset($this->selectedLog);
    }

    /** The message's own reason, with anything secret-shaped scrubbed before it reaches the page. */
    public static function reason(NotifyLog $log): ?string
    {
        $reason = $log->failure_reason ?: $log->last_error;

        return $reason ? Redactor::scrubError($reason) : null;
    }

    #[On('notify.sent')]
    public function refresh(): void
    {
        unset($this->logs, $this->selectedLog);
    }

    public function render()
    {
        return view('livewire.notify.notification-center');
    }
}
