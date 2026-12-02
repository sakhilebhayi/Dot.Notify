<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Jetstream\Events\TeamCreated;
use Laravel\Jetstream\Events\TeamDeleted;
use Laravel\Jetstream\Events\TeamUpdated;
use Laravel\Jetstream\Team as JetstreamTeam;

class Team extends JetstreamTeam
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'personal_team',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => TeamCreated::class,
        'updated' => TeamUpdated::class,
        'deleted' => TeamDeleted::class,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'personal_team' => 'boolean',
        ];
    }

    /**
     * Typed copies of the Jetstream relations (same keys and models), so static analysis knows what they return.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<TeamInvitation, $this>
     */
    public function teamInvitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }

    /**
     * @return HasMany<NotifyChannel, $this>
     */
    public function notifyChannels(): HasMany
    {
        return $this->hasMany(NotifyChannel::class);
    }

    /**
     * @return HasMany<NotifyTemplate, $this>
     */
    public function notifyTemplates(): HasMany
    {
        return $this->hasMany(NotifyTemplate::class);
    }

    /**
     * @return HasMany<NotifyLog, $this>
     */
    public function notifyLogs(): HasMany
    {
        return $this->hasMany(NotifyLog::class);
    }

    /**
     * @return HasMany<NotifyRule, $this>
     */
    public function notifyRules(): HasMany
    {
        return $this->hasMany(NotifyRule::class);
    }

    /**
     * @return HasMany<NotifyWebhook, $this>
     */
    public function notifyWebhooks(): HasMany
    {
        return $this->hasMany(NotifyWebhook::class);
    }

    /**
     * @return HasMany<NotifyInboundEvent, $this>
     */
    public function notifyInboundEvents(): HasMany
    {
        return $this->hasMany(NotifyInboundEvent::class);
    }
}
