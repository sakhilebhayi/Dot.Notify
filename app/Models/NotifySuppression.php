<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** EA-3: an address (hashed) that is not emailed again. See the migration for the columns. */
class NotifySuppression extends Model
{
    protected $table = 'notify_suppressions';

    protected $fillable = ['email_hash', 'team_id', 'event', 'reason'];

    public static function hash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    /** The reason this address may not be emailed for this company and event, or null. A hard bounce applies everywhere. */
    public static function reasonFor(string $email, int $teamId, ?string $event): ?string
    {
        $events = array_values(array_filter(['', (string) $event, self::family((string) $event)], fn ($e) => $e !== null));

        return static::query()
            ->where('email_hash', self::hash($email))
            ->where(fn ($q) => $q->whereNull('team_id')->orWhere('team_id', $teamId))
            ->whereIn('event', array_unique($events))
            ->orderByRaw("case when reason = 'hard_bounce' then 0 else 1 end")
            ->value('reason');
    }

    public static function record(string $emailHash, ?int $teamId, string $event, string $reason): void
    {
        static::query()->firstOrCreate(
            ['email_hash' => $emailHash, 'team_id' => $teamId, 'event' => $event],
            ['reason' => $reason],
        );
    }

    /** "projects.task_assigned" -> "projects.*" (the family an unsubscribe from one notice may name). */
    private static function family(string $event): ?string
    {
        return str_contains($event, '.') ? strstr($event, '.', true).'.*' : null;
    }
}
