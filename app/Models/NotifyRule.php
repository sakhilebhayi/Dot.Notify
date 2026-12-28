<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class NotifyRule extends Model
{
    use HasTeamScope;

    protected $table = 'notify_rules';

    protected $fillable = [
        'team_id',
        'template_id',
        'channel_id',
        'trigger_event',
        'conditions',
        'rate_ceiling_per_hour',
        'is_active',
    ];

    protected $casts = [
        'conditions' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<NotifyTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(NotifyTemplate::class, 'template_id');
    }

    /**
     * @return BelongsTo<NotifyChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(NotifyChannel::class, 'channel_id');
    }

    /**
     * @return HasMany<NotifyLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(NotifyLog::class, 'rule_id');
    }

    /**
     * Governance hardening (wiki.md §6, citing the 2026-02 incident: "a
     * platform's alert class fired on a misconfigured threshold, sending
     * 40x normal volume in one day"). Opt-in — a rule with no
     * rate_ceiling_per_hour set is never capped, matching pre-existing
     * behavior for every rule created before this pass.
     *
     * Ask inside the transaction that then adds the log: the answer only holds until that transaction ends.
     */
    public function isOverRateCeiling(): bool
    {
        if (! $this->rate_ceiling_per_hour) {
            return false;
        }

        // One at a time per rule. MariaDB lets events in side by side, and each would count before the others had added theirs. Both reads take
        // the newest committed rows, not the picture this transaction started with. SQLite has one writer at a time and ignores the locks.
        static::withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->value('id');

        return $this->logs()->where('created_at', '>=', now()->subHour())->lockForUpdate()->count() >= $this->rate_ceiling_per_hour;
    }

    /**
     * A rule may only point at its own team's channel and template. The
     * Livewire form checks this too, but every other writer (tinker, a future
     * API, an import) goes through here, so a rule can never route one team's
     * notifications through another team's channel.
     */
    protected static function booted(): void
    {
        static::saving(function (self $rule) {
            $checks = [
                'channel_id' => [NotifyChannel::class, 'channel'],
                'template_id' => [NotifyTemplate::class, 'template'],
            ];

            foreach ($checks as $column => [$model, $label]) {
                if ($rule->{$column} === null) {
                    continue;
                }

                if ($rule->exists && ! $rule->isDirty([$column, 'team_id'])) {
                    continue;
                }

                $ownerTeamId = $model::withoutGlobalScopes()->whereKey($rule->{$column})->value('team_id');

                if ($ownerTeamId === null || (int) $ownerTeamId !== (int) $rule->team_id) {
                    throw ValidationException::withMessages([$column => "The selected {$label} does not belong to this team."]);
                }
            }
        });
    }
}
