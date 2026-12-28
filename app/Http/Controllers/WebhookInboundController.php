<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverNotifyLog;
use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifyWebhook;
use App\Models\Team;
use App\Services\Notify\Redactor;
use App\Services\Notify\RuleConditions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Receives inbound HTTP webhooks from third-party systems (Stripe, GitHub,
 * etc.) at POST /webhooks/{token}. Deliberately NOT behind auth:sanctum or
 * the session guard — the caller is an external system, not a logged-in
 * user — so this route sits outside the app's normal authenticated route
 * group and is rate-limited instead (see routes/web.php).
 *
 * Authentication here is two-factor by design:
 *   1. {token} identifies *which* NotifyWebhook (App\Models\NotifyWebhook::endpoint_token).
 *   2. The `X-Dot-Signature` header proves the caller holds that webhook's
 *      `signing_secret`. EA-1 (S-05): the signature is
 *      hash_hmac('sha256', "{X-Dot-Timestamp}.{raw body}", $signing_secret)
 *      (bare hex or "sha256=<hex>", the same scheme Notify uses for its own
 *      outgoing webhooks), the timestamp must be within five minutes, and a
 *      signature is accepted once: a replay inside the window is answered 200
 *      without creating anything.
 *
 * Both an unknown token and a known token with a bad/missing signature
 * return the exact same generic 401 — deliberately, so a caller can never
 * use the response to tell "this token doesn't exist" apart from "this
 * token exists but you don't have its secret" (see acid_test_generic_401
 * pattern verified in tests/Feature/Notify/WebhookInboundTest.php).
 */
class WebhookInboundController extends Controller
{
    public function receive(Request $request, string $token): JsonResponse
    {
        $webhook = NotifyWebhook::where('endpoint_token', $token)->first();

        // Always derive *some* secret and always run hash_hmac + hash_equals,
        // even for an unknown token, so an unknown-token request costs
        // roughly the same as a known-token-bad-signature request rather
        // than short-circuiting immediately on the DB miss.
        $secret = $webhook->signing_secret ?? hash('sha256', 'unknown-webhook-token:'.$token);
        $rawBody = $request->getContent();
        $timestamp = (int) $request->header('X-Dot-Timestamp');
        $providedSignature = (string) $request->header('X-Dot-Signature', '');
        $providedSignature = str_starts_with($providedSignature, 'sha256=') ? substr($providedSignature, 7) : $providedSignature;
        $expectedSignature = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        $tolerance = (int) config('notify.webhooks.tolerance', 300);

        $verified = $webhook !== null
            && $webhook->is_active
            && $providedSignature !== ''
            && hash_equals($expectedSignature, $providedSignature)
            && $timestamp !== 0
            && abs(now()->timestamp - $timestamp) <= $tolerance;

        if (! $verified) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        // One use per signature: kept for twice the window, after which the timestamp is stale anyway.
        if (! Cache::add('notify-webhook-seen:'.$webhook->id.':'.hash('sha256', $providedSignature), 1, $tolerance * 2)) {
            return response()->json(['status' => 'received'], 200);
        }

        $decoded = json_decode($rawBody, true);
        $decoded = $decoded;
        // EA-1 (S-06): secret-looking keys are masked before anything is stored or rendered.
        $payload = Redactor::payload($decoded, []);

        $sourceEvent = $payload['event'] ?? $payload['type'] ?? null;
        $triggerEvent = $webhook->resolveTriggerEvent($sourceEvent);

        $webhook->forceFill(['last_received_at' => now()])->save();

        $inboundEvent = NotifyInboundEvent::create([
            'team_id' => $webhook->team_id,
            'notify_webhook_id' => $webhook->id,
            'payload' => $payload,
            // An outside system names its events as it likes; the column holds 255 characters.
            'source_event' => is_string($sourceEvent) ? mb_substr($sourceEvent, 0, 255) : $sourceEvent,
            'trigger_event' => $triggerEvent,
            'verified_at' => now(),
            'status' => 'received',
        ]);

        if ($triggerEvent === null) {
            $inboundEvent->update([
                'status' => 'ignored',
                'note' => 'No event_map entry for source event "'.($sourceEvent ?? 'null').'".',
            ]);

            return response()->json(['status' => 'received'], 200);
        }

        // Route into the existing send pipeline: a NotifyRule maps a
        // trigger_event to a template + channel; a NotifyLog is the same
        // per-recipient audit record NotifyBatch/manual sends create today
        // (see wiki.md §3-4). This pass creates the log in "queued" status,
        // matching NotifyLog's documented status lifecycle — actually
        // dispatching it to a channel driver is the pre-existing send
        // pipeline gap noted in wiki.md, not something introduced here.
        $rule = NotifyRule::where('team_id', $webhook->team_id)
            ->where('trigger_event', $triggerEvent)
            ->where('is_active', true)
            ->first();

        if (! $rule) {
            $inboundEvent->update([
                'status' => 'ignored',
                'note' => "No active NotifyRule for trigger_event \"{$triggerEvent}\".",
            ]);

            return response()->json(['status' => 'received'], 200);
        }

        // Governance hardening (wiki.md §6, citing the real 2026-02
        // incident: a misconfigured threshold sent 40x normal volume in
        // one day). Opt-in per rule via rate_ceiling_per_hour -- a rule
        // with no ceiling set behaves exactly as before this check
        // existed. This is the one real call site where an external
        // system can trigger unbounded NotifyLog creation from a single
        // NotifyRule; NotifySchedule's recipients list is inherently
        // bounded, so it doesn't need the same guard.
        // EA-8 (F-02): the rule's own conditions, tested against the incoming payload.
        if (! RuleConditions::pass($rule->conditions, is_array($decoded) ? $decoded : [])) {
            $inboundEvent->update([
                'status' => 'ignored',
                'note' => "The rule's conditions for \"{$triggerEvent}\" were not met; nothing was sent.",
            ]);

            return response()->json(['status' => 'received'], 200);
        }

        $template = $rule->template;
        $named = $decoded['recipient'] ?? $decoded['email'] ?? null;

        // EA-1 (S-06): a third-party system may only address someone in the company (a Dot.Notify member of the
        // webhook's company). Anyone else is refused and recorded; nothing is sent.
        if (is_string($named) && $named !== '' && ! $this->isMember((int) $webhook->team_id, $named)) {
            $inboundEvent->update(['status' => 'ignored', 'note' => 'The recipient is not a member of this company; nothing was sent.']);

            return response()->json(['status' => 'received'], 200);
        }

        $recipient = is_string($named) && $named !== '' ? $named : "webhook:{$webhook->id}";
        $values = array_filter($payload, 'is_scalar');

        // The count and the new log belong together: see NotifyRule::isOverRateCeiling().
        $log = DB::transaction(function () use ($rule, $inboundEvent, $triggerEvent, $webhook, $recipient, $template, $values): ?NotifyLog {
            if ($rule->isOverRateCeiling()) {
                $inboundEvent->update([
                    'status' => 'ignored',
                    'note' => "Rate ceiling ({$rule->rate_ceiling_per_hour}/hour) exceeded for trigger_event \"{$triggerEvent}\".",
                ]);

                return null;
            }

            $log = NotifyLog::create([
                'team_id' => $webhook->team_id,
                'channel_id' => $rule->channel_id,
                'template_id' => $rule->template_id,
                'rule_id' => $rule->id,
                'recipient' => $recipient,
                'subject' => $template?->renderSubject($values),
                'body_preview' => $template ? $template->render($values) : null,
                // EA-1 (S-16): carried like ingested events, so per-event opt-outs apply to webhook sends too.
                'event' => $triggerEvent,
                'notification_type' => 'transactional',
                'status' => 'queued',
            ]);

            $inboundEvent->update([
                'status' => 'routed',
                'notify_log_id' => $log->id,
            ]);

            return $log;
        }, 3);

        if ($log === null) {
            return response()->json(['status' => 'received'], 200);
        }

        // EA-2 (R-06): delivered at once; the sweeper still catches a log that could not be enqueued.
        try {
            DeliverNotifyLog::dispatch($log->id);
        } catch (\Throwable) {
            // Left queued for the sweeper.
        }

        return response()->json(['status' => 'received'], 200);
    }

    private function isMember(int $teamId, string $email): bool
    {
        $team = Team::find($teamId);

        return $team !== null && $team->hasUserWithEmail($email);
    }
}
