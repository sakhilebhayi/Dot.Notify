<?php

namespace App\Services\Notify;

use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\EntitlementClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * EA-1: what a calling platform may do once its signature is proved (S-01, S-02, S-04).
 *
 *  - company   the company must hold the calling platform, as InfoDot says (no answer: allowed, logged by the client;
 *              an InfoDot outage never stops delivery).
 *  - event     a catalogued event belongs to its catalogue platform (EventIngestor already refuses a foreign one); any
 *              other event name belongs to the first platform that sent it (table notify_event_owners).
 *  - recipient for an event outside the catalogue, or a catalogued one whose audience is "members", the recipient must be in the company: a Dot.Notify member with that
 *              address, or a person InfoDot confirms (recipient.user_uuid). Catalogued events filter their data and
 *              links to the sending platform, so they may address people outside the company (bidders, candidates).
 *
 * Each check answers null (allowed) or a refusal: [HTTP status, error code].
 */
class IngestGate
{
    public function __construct(
        private readonly EntitlementClient $entitlements,
        private readonly NotifyEventCatalogue $catalogue,
    ) {}

    /** @return array{0: int, 1: string}|null */
    public function company(Team $team, string $platform): ?array
    {
        if (! config('notify.ingest.platform_check', true) || blank($team->infodot_team_uuid)) {
            return null;
        }

        return $this->entitlements->holdsPlatform((string) $team->infodot_team_uuid, $platform) === false
            ? [403, 'platform_not_held']
            : null;
    }

    /** @return array{0: int, 1: string}|null */
    public function event(string $platform, string $event): ?array
    {
        if ($this->catalogue->owner($event) !== null) {
            return null;
        }

        try {
            DB::table('notify_event_owners')->insertOrIgnore([
                'event' => $event, 'platform' => $platform, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request claimed it first; read who.
        }

        $owner = DB::table('notify_event_owners')->where('event', $event)->value('platform');

        return $owner === null || $owner === $platform ? null : [422, 'event_belongs_to_another_platform'];
    }

    /**
     * @param  array<string, mixed>  $recipient
     * @return array{0: int, 1: string}|null
     */
    public function recipient(Team $team, string $platform, string $event, array $recipient): ?array
    {
        if (config('notify.ingest.recipients', 'members') === 'any') {
            return null;
        }

        // A catalogued event: its own platform's data is filtered; another platform's is emptied and never routed
        // (EventIngestor records it as no_rule). It may reach outside the company unless the catalogue says its
        // audience is the company's members (EA-2: the Sheet and Projects families).
        $definition = $this->catalogue->find($event, $platform);

        if (($definition !== null && $definition['audience'] !== 'members') || ($definition === null && $this->catalogue->owner($event) !== null)) {
            return null;
        }

        $email = strtolower(trim((string) ($recipient['email'] ?? $recipient['user_email'] ?? '')));
        $personUuid = is_string($recipient['user_uuid'] ?? null) ? $recipient['user_uuid'] : null;

        $known = $personUuid !== null ? User::where('infodot_user_uuid', $personUuid)->first() : null;

        // A person Notify already knows must be addressed at the address Notify has for them.
        if ($known !== null && strtolower($known->email) !== $email) {
            return [422, 'recipient_not_member'];
        }

        if ($email !== '' && $this->isMemberEmail($team, $email)) {
            return null;
        }

        if ($personUuid === null || blank($team->infodot_team_uuid)) {
            return [422, 'recipient_not_member'];
        }

        return match ($this->entitlements->isMember((string) $team->infodot_team_uuid, $personUuid)) {
            true => null,
            false => [422, 'recipient_not_member'],
            null => [503, 'membership_unknown'],
        };
    }

    private function isMemberEmail(Team $team, string $email): bool
    {
        $owner = $team->owner()->first();

        if ($owner !== null && strtolower($owner->email) === $email) {
            return true;
        }

        return $team->users()->whereRaw('lower(users.email) = ?', [$email])->exists();
    }
}
