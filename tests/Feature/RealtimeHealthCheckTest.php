<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * /up/realtime walks each link of the real-time chain independently
 * (broadcasting config -> queue -> reverb:start process) so it can report
 * which one broke instead of just "unhealthy". Laravel's own /up only
 * proves the app boots. Same shape as Dot.Mines'
 * RealtimeHealthCheckTest (the ecosystem reference implementation).
 */
class RealtimeHealthCheckTest extends TestCase
{
    private function configureHealthyBroadcasting(): void
    {
        config([
            'notify.health_token' => 'monitor-token',
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app-id',
        ]);
    }

    public function test_reports_healthy_when_every_link_is_up(): void
    {
        $this->configureHealthyBroadcasting();
        config(['queue.default' => 'database']);

        // Simulate a running reverb:start process with a real listening socket.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, "Could not bind a test socket: {$errstr}");
        [, $port] = explode(':', stream_socket_get_name($server, false));
        config(['reverb.servers.reverb.host' => '127.0.0.1', 'reverb.servers.reverb.port' => $port]);

        $response = $this->getJson('/up/realtime', ['X-Health-Token' => 'monitor-token']);

        fclose($server);

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.broadcasting_config.status', 'ok')
            ->assertJsonPath('checks.queue_connection.status', 'ok')
            ->assertJsonPath('checks.reverb_process.status', 'ok');
    }

    public function test_is_not_found_where_live_updates_are_not_switched_on(): void
    {
        config(['broadcasting.default' => 'log', 'notify.health_token' => 'monitor-token']);

        $this->getJson('/up/realtime', ['X-Health-Token' => 'monitor-token'])->assertNotFound();
    }

    public function test_shows_the_status_only_without_the_token(): void
    {
        $this->configureHealthyBroadcasting();
        config(['reverb.servers.reverb.host' => '127.0.0.1', 'reverb.servers.reverb.port' => 1]);

        $this->getJson('/up/realtime')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'degraded']);

        $this->getJson('/up/realtime', ['X-Health-Token' => 'wrong'])->assertExactJson(['status' => 'degraded']);
    }

    public function test_reports_degraded_when_reverb_credentials_are_missing(): void
    {
        config([
            'notify.health_token' => 'monitor-token',
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => null,
            'broadcasting.connections.reverb.secret' => null,
            'broadcasting.connections.reverb.app_id' => null,
            'queue.default' => 'database',
        ]);

        $this->getJson('/up/realtime', ['X-Health-Token' => 'monitor-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.broadcasting_config.status', 'fail');
    }

    public function test_reports_degraded_when_reverb_process_is_unreachable(): void
    {
        $this->configureHealthyBroadcasting();
        config([
            'queue.default' => 'database',
            // Port 1 is reserved and nothing will ever be listening on it locally.
            'reverb.servers.reverb.host' => '127.0.0.1',
            'reverb.servers.reverb.port' => 1,
        ]);

        $this->getJson('/up/realtime', ['X-Health-Token' => 'monitor-token'])
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.reverb_process.status', 'fail');
    }

    public function test_reports_degraded_when_redis_queue_connection_is_unreachable(): void
    {
        $this->configureHealthyBroadcasting();
        config([
            'queue.default' => 'redis',
            'database.redis.default.host' => '127.0.0.1',
            'database.redis.default.port' => 1,
        ]);

        $this->getJson('/up/realtime', ['X-Health-Token' => 'monitor-token'])
            ->assertStatus(503)
            ->assertJsonPath('checks.queue_connection.status', 'fail');
    }
}
