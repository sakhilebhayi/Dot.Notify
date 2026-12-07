<?php

/*
|--------------------------------------------------------------------------
| Dot.Notify service settings
|--------------------------------------------------------------------------
*/

// Platform keys come from the shared ecosystem registry, so a new Dot app
// only needs NOTIFY_INGEST_SECRET_<KEY> in .env to be able to call.
$platformKeys = array_keys((require __DIR__.'/ecosystem.php')['platforms']);

return [

    // EA-7 (O-04): the shared secret that lets /up/realtime show its detail. Blank = the status only.
    'health_token' => env('NOTIFY_HEALTH_TOKEN', ''),

    'ingest' => [
        /*
        | POST /api/ingest/events is server to server. The CALLER signs
        | "{timestamp}.{raw body}" with HMAC-SHA256 using its own platform
        | secret; Notify verifies. A blank secret means that platform cannot
        | call at all. Generate with: php -r 'echo bin2hex(random_bytes(32));'
        */
        'secrets' => collect($platformKeys)
            ->mapWithKeys(fn (string $key) => [$key => (string) env('NOTIFY_INGEST_SECRET_'.strtoupper($key), '')])
            ->all(),

        // Seconds a signed timestamp stays valid either side of "now".
        'tolerance' => 300,

        // Accepted events per platform + company per minute.
        'rate_limit_per_minute' => (int) env('NOTIFY_INGEST_RATE_LIMIT', 120),

        'max_body_bytes' => 65536,

        /*
        | EA-1 (S-11): a platform's previous secret, accepted beside the current one while the platform is moved to
        | a new secret. Leave blank outside a rotation.
        */
        'previous_secrets' => collect($platformKeys)
            ->mapWithKeys(fn (string $key) => [$key => (string) env('NOTIFY_INGEST_SECRET_'.strtoupper($key).'_PREVIOUS', '')])
            ->all(),

        /*
        | EA-1 (S-01, S-02). Who an event may be sent to, and from whom.
        |
        | recipients  "members": an event that is NOT in the catalogue (free-form data, the company's own template)
        |             goes only to a member of the company: a Dot.Notify member with that address, or a person InfoDot
        |             confirms is in the company (recipient.user_uuid). Catalogued events keep any recipient, because
        |             their data and links are filtered to the sending platform (auction bidders, HR candidates and
        |             riders are outside the company by design). "any" turns the member check off (owner's switch).
        | platform_check  refuse an event for a company that InfoDot says does not hold the sending platform.
        */
        'recipients' => env('NOTIFY_INGEST_RECIPIENTS', 'members'),
        'platform_check' => (bool) env('NOTIFY_INGEST_PLATFORM_CHECK', true),
    ],

    'webhooks' => [
        // EA-1 (S-05): inbound webhooks sign "{timestamp}.{raw body}"; the timestamp must be this fresh.
        'tolerance' => 300,
    ],

    /*
    | A daily aggregate snapshot (counts from the delivery log, per company) is published to Dot.Analytics'
    | server-to-server ingest (POST /api/ingest/snapshots, queued). Both the URL and the secret must be set or
    | nothing is sent. The secret is this platform's ANALYTICS_INGEST_SECRET_NOTIFY value from Dot.Analytics'
    | .env. The breaker stops calling an Analytics that fails `breaker_threshold` times in a row, for
    | `breaker_cooldown` seconds.
    */
    'analytics' => [
        'url' => env('ANALYTICS_INGEST_URL'),
        'secret' => env('ANALYTICS_INGEST_SECRET'),
        'platform' => env('ANALYTICS_PLATFORM_KEY', 'notify'),
        'timeout' => 5,
        'breaker_threshold' => 5,
        'breaker_cooldown' => 300,
    ],

    /*
    | EA-3 (D-01, POPIA s14): how long personal information is kept (notify:prune, daily). The owner sets the periods;
    | these are the proposed defaults.
    */
    'retention' => [
        'log_days' => (int) env('NOTIFY_RETENTION_LOG_DAYS', 90),
        'payload_days' => (int) env('NOTIFY_RETENTION_PAYLOAD_DAYS', 30),
        'notification_days' => (int) env('NOTIFY_RETENTION_NOTIFICATION_DAYS', 90),
        'failed_job_days' => (int) env('NOTIFY_RETENTION_FAILED_JOB_DAYS', 30),
    ],

    // R-81 phase 3: a company first created here from InfoDot starts with an email channel and every catalogued email
    // notice switched on. Off by default; it never touches a company that already has a channel or a rule.
    'default_rules' => [
        'enabled' => (bool) env('NOTIFY_DEFAULT_RULES', false),
    ],

    'delivery' => [
        // EA-3 (E-01, POPIA s69): direct marketing needs the recipient's consent, which Dot.Notify does not record.
        'allow_marketing' => (bool) env('NOTIFY_ALLOW_MARKETING', false),

        // Total sends tried per notification (first try included).
        'max_attempts' => 5,

        // notify:dispatch-queued enqueues at most this many due logs per run.
        'sweep_batch' => 100,

        // A row stuck in "sending" this long means a worker died mid-send.
        'stale_sending_minutes' => 15,

        'http_timeout' => 5,
    ],

];
