<?php

/*
| Browser protections sent on every response (EA-1, S-07; fleet pattern R-22). See App\Http\Middleware\SecurityHeaders.
*/
return [
    // Enforce the Content-Security-Policy; false sends it report-only (switch back without a deploy of code).
    'csp_enforce' => (bool) env('SECURITY_CSP_ENFORCE', true),

    // Strict-Transport-Security max-age, sent on https responses only. 0 turns it off.
    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),

    // Extra connect-src origins (space separated), e.g. a Reverb websocket "wss://ws.example.com" on a VPS.
    'connect_src' => env('SECURITY_CSP_CONNECT_SRC', ''),
];
