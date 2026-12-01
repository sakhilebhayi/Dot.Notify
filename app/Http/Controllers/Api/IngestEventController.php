<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\Notify\EventIngestor;
use App\Services\Notify\IngestGate;
use App\Services\Notify\IngestSignature;
use App\Services\Notify\InvalidEventData;
use App\Services\Notify\UnknownChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * POST /api/ingest/events: a Dot app tells Notify "this happened to this
 * company, tell this person". Server to server; no user session.
 *
 * Authentication: the calling platform signs "{timestamp}.{raw body}" with its
 * own secret (config notify.ingest.secrets, from NOTIFY_INGEST_SECRET_<KEY>);
 * see IngestSignature. Unknown platform, blank secret, bad or stale signature
 * all return the same generic 401.
 *
 * Responses: 202 {id, status} for a new event, 200 {id, status} for a replay of
 * the same (company, platform, idempotency_key), 404 for an unknown company,
 * 422 for a bad payload, channel or (for a catalogued event) data, 429 when the platform+company rate limit
 * is hit. EA-1: 403 platform_not_held (InfoDot says the company does not hold the calling platform), 422
 * event_belongs_to_another_platform, 422 recipient_not_member (an uncatalogued event addressed outside the company),
 * 503 membership_unknown (InfoDot could not confirm the recipient; try again later). status is routed (queued for delivery), no_rule (company has no
 * active rule for the event: nothing sent, and no rule is ever created here),
 * ignored (rule rate ceiling) or failed (rule unusable).
 */
class IngestEventController extends Controller
{
    private const EVENT_NAME = '/^[A-Za-z0-9][A-Za-z0-9._:\-]*$/';

    public function __invoke(Request $request, EventIngestor $ingestor, IngestGate $gate): JsonResponse
    {
        $raw = $request->getContent();

        if (strlen($raw) > (int) config('notify.ingest.max_body_bytes', 65536)) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }

        $decoded = json_decode($raw, true);
        $decoded = is_array($decoded) ? $decoded : [];

        $platform = is_string($decoded['platform'] ?? null) ? strtolower($decoded['platform']) : '';
        $secret = (string) (config('notify.ingest.secrets')[$platform] ?? '');
        $previous = (string) (config('notify.ingest.previous_secrets')[$platform] ?? '');

        if (! IngestSignature::valid($request, $secret) && ($previous === '' || ! IngestSignature::valid($request, $previous))) {
            return response()->json(['error' => 'invalid_request'], 401);
        }

        $validator = Validator::make($decoded, [
            'platform' => ['required', 'string', 'max:40'],
            'company_uuid' => ['required', 'uuid'],
            'event' => ['required', 'string', 'max:150', 'regex:'.self::EVENT_NAME],
            'recipient' => ['required', 'array'],
            'recipient.email' => ['nullable', 'string', 'email', 'max:254'],
            'recipient.user_email' => ['nullable', 'string', 'email', 'max:254'],
            'recipient.user_uuid' => ['nullable', 'uuid'],
            'data' => ['nullable', 'array'],
            'idempotency_key' => ['required', 'string', 'max:120'],
            'channel' => ['nullable', function (string $attribute, mixed $value, \Closure $fail) {
                if (! (is_int($value) || (is_string($value) && mb_strlen($value) <= 100))) {
                    $fail('The channel must be a channel name or id.');
                }
            }],
            'sensitive' => ['nullable', 'array', 'max:50'],
            'sensitive.*' => ['string', 'max:100'],
            'notification_type' => ['nullable', Rule::in(['marketing', 'transactional', 'security', 'product_updates'])],
        ]);

        $validator->after(function ($validator) use ($decoded) {
            if (empty($decoded['recipient']['email'] ?? null) && empty($decoded['recipient']['user_email'] ?? null)) {
                $validator->errors()->add('recipient', 'A recipient email or user_email is required.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['error' => 'invalid_request', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $data['platform'] = $platform;

        $limitKey = "notify-ingest:{$platform}:{$data['company_uuid']}";
        if (RateLimiter::tooManyAttempts($limitKey, (int) config('notify.ingest.rate_limit_per_minute', 120))) {
            return response()->json(['error' => 'rate_limited'], 429, ['Retry-After' => RateLimiter::availableIn($limitKey)]);
        }
        RateLimiter::hit($limitKey, 60);

        $team = Team::where('infodot_team_uuid', $data['company_uuid'])->first();

        if (! $team) {
            return response()->json(['error' => 'not_found'], 404);
        }

        // EA-1: the company must hold the calling platform, the event name must be the platform's own, and an
        // uncatalogued event may only go to someone in the company (see IngestGate).
        $refusal = $gate->company($team, $platform)
            ?? $gate->event($platform, $data['event'])
            ?? $gate->recipient($team, $platform, $data['event'], (array) $data['recipient']);

        if ($refusal !== null) {
            [$status, $code] = $refusal;

            return response()->json(['error' => $code], $status, $status === 503 ? ['Retry-After' => 60] : []);
        }

        try {
            [$event, $replay] = $ingestor->ingest($team, $data);
        } catch (UnknownChannel) {
            return response()->json(['error' => 'unknown_channel'], 422);
        } catch (InvalidEventData $e) {
            return response()->json(['error' => 'invalid_request', 'errors' => $e->errors()], 422);
        }

        return response()->json(['id' => $event->id, 'status' => $event->status], $replay ? 200 : 202);
    }
}
