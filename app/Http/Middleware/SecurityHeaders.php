<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections on every response (EA-1, S-07; the fleet pattern from R-22 and Dot.Files).
 *
 * Every header is enforced, the Content-Security-Policy included (config security.csp_enforce returns it to
 * report-only). Livewire and Alpine evaluate expressions, which needs 'unsafe-eval'; every script, style and font is
 * this site's own (Vite build, public/dot-ui). The only outside image host is ui-avatars (Jetstream's default
 * profile photo). A header a route already set is left alone.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $connect = trim("'self' ".(string) config('security.connect_src', ''));

        $csp = "default-src 'self'; "
            ."script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
            ."style-src 'self' 'unsafe-inline'; "
            ."font-src 'self' data:; "
            ."img-src 'self' data: blob: https://ui-avatars.com; "
            ."connect-src {$connect}; frame-src 'self'; frame-ancestors 'self'; object-src 'none'; "
            ."base-uri 'self'";

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            config('security.csp_enforce', true) ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only' => $csp,
        ];

        $hsts = (int) config('security.hsts_seconds', 15552000);
        if ($request->isSecure() && $hsts > 0) {
            $headers['Strict-Transport-Security'] = 'max-age='.$hsts;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
