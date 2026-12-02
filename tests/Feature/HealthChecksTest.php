<?php

namespace Tests\Feature;

use App\Console\Commands\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EA-7 (O-05): /up also fails when the queue worker has stopped; /up/scheduler reads the cron heartbeat.
 */
class HealthChecksTest extends TestCase
{
    use RefreshDatabase;

    private function queueJob(int $availableAt, ?int $reservedAt = null): void
    {
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt, 'available_at' => $availableAt, 'created_at' => $availableAt]);
    }

    public function test_up_fails_when_a_queued_job_has_waited_past_the_limit(): void
    {
        config(['queue.default' => 'database', 'app.debug' => false]);
        $this->queueJob(now()->subMinutes(45)->timestamp);

        $this->get('/up')->assertStatus(500);
    }

    public function test_up_stays_green_for_a_recent_job_and_for_one_a_worker_has_taken(): void
    {
        config(['queue.default' => 'database']);
        $this->queueJob(now()->subMinutes(2)->timestamp);
        $this->queueJob(now()->subMinutes(90)->timestamp, now()->subMinute()->timestamp);

        $this->get('/up')->assertOk();
    }

    public function test_the_scheduler_answers_ok_while_the_heartbeat_is_fresh(): void
    {
        Cache::forever(Heartbeat::KEY, now()->subMinutes(2)->timestamp);

        $this->getJson('/up/scheduler')
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'minutes_since_heartbeat' => 2]);
    }

    public function test_the_scheduler_warns_when_the_heartbeat_is_old_or_missing(): void
    {
        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('status', 'stale')->assertJsonPath('minutes_since_heartbeat', null);

        Cache::forever(Heartbeat::KEY, now()->subMinutes(30)->timestamp);

        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('minutes_since_heartbeat', 30);
    }
}
