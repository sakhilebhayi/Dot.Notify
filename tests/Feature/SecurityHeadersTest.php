<?php

namespace Tests\Feature;

use Tests\TestCase;

/** EA-1 (S-07): browser protections on every response. */
class SecurityHeadersTest extends TestCase
{
    public function test_pages_health_and_the_api_carry_the_baseline_headers(): void
    {
        foreach (['/', '/up', '/terms-of-service'] as $path) {
            $response = $this->get($path);

            $response->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $this->assertStringContainsString("frame-ancestors 'self'", (string) $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("object-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        }

        $this->postJson('/api/ingest/events', [])->assertStatus(401)->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_hsts_is_sent_over_https_only(): void
    {
        $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security', 'max-age=15552000');
        $this->get('http://localhost/up')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_the_policy_can_be_returned_to_report_only(): void
    {
        config(['security.csp_enforce' => false]);

        $this->get('/up')->assertHeaderMissing('Content-Security-Policy')->assertHeader('Content-Security-Policy-Report-Only');
    }
}
