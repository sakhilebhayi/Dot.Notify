<?php

use App\Http\Middleware\EnsureCompanyEntitledForBroadcast;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Inbound webhooks (routes/web.php: POST /webhooks/{token}) are
        // called by external systems with no browser session and no CSRF
        // token — they authenticate via the X-Dot-Signature HMAC scheme in
        // WebhookInboundController instead. Exempt only this path.
        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
            // EA-3: one-click unsubscribe (RFC 8058) is a POST from a mail client; the signed URL is the proof.
            'unsubscribe',
        ]);

        // R-50: broadcasting auth honours the company's entitlement too (see the class).
        $middleware->appendToGroup('web', EnsureCompanyEntitledForBroadcast::class);

        // EA-1 (S-07): browser protections on every response, API and health checks included.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
