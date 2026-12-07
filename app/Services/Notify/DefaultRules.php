<?php

namespace App\Services\Notify;

use App\Models\NotifyChannel;
use App\Models\NotifyRule;
use App\Models\Team;

/**
 * What a company starts with (R-81 phase 3): an email channel and every catalogued email notice switched on, so a new
 * company's people are told about their work without anyone opening Dot.Notify first.
 *
 * It runs once, when the company is first created here from InfoDot, and only when `notify.default_rules.enabled` is
 * on (off by default). A company that already has a channel or a rule of its own is never touched, and nothing here
 * is forced: every notice it switches on can be switched off again under Connected apps.
 */
class DefaultRules
{
    public function __construct(private readonly NotifyEventCatalogue $catalogue, private readonly EventEnabler $enabler) {}

    /** @return bool whether the defaults were given */
    public function give(Team $team): bool
    {
        if (! config('notify.default_rules.enabled') || $team->personal_team || $this->hasItsOwn($team)) {
            return false;
        }

        NotifyChannel::create(['team_id' => $team->id, 'type' => 'email', 'name' => 'Email', 'is_active' => true]);

        foreach ($this->catalogue->all() as $event => $definition) {
            if (($definition['channel'] ?? 'email') === 'email') {
                $this->enabler->enable($team, (string) $definition['platform'], (string) $event);
            }
        }

        return true;
    }

    private function hasItsOwn(Team $team): bool
    {
        return NotifyChannel::withoutGlobalScopes()->where('team_id', $team->id)->exists()
            || NotifyRule::withoutGlobalScopes()->where('team_id', $team->id)->exists();
    }
}
