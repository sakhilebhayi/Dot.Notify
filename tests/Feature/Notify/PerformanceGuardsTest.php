<?php

namespace Tests\Feature\Notify;

use App\Livewire\Notify\NotificationCenter;
use App\Models\NotifyLog;
use App\Models\User;
use App\Support\HeaderSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-6: the indexes exist, search counts are bounded, and % and _ typed into search are literal. */
class PerformanceGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_hot_paths_have_their_indexes(): void
    {
        $indexes = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns')->map(fn ($c) => implode(',', $c))->all();

        $this->assertContains('team_id,created_at', $indexes('notify_logs'));
        $this->assertContains('team_id,status,channel_id,sent_at', $indexes('notify_logs'));
        $this->assertContains('created_at', $indexes('notify_logs'));
        $this->assertContains('team_id,trigger_event,is_active', $indexes('notify_rules'));
        $this->assertContains('created_at', $indexes('notify_inbound_events'));
        $this->assertContains('is_active,next_run_at', $indexes('notify_schedules'));
    }

    public function test_search_counts_stop_at_the_cap_and_say_so(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $rows = [];
        foreach (range(1, HeaderSearch::COUNT_CAP + 20) as $i) {
            $rows[] = ['team_id' => $user->currentTeam->id, 'recipient' => "p{$i}@example.test", 'subject' => 'Invoice', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('notify_logs')->insert($chunk);
        }

        $messages = collect(HeaderSearch::run($user, 'Invoice')['groups'])->firstWhere('key', 'log');

        $this->assertTrue($messages['capped']);
        $this->assertSame(HeaderSearch::COUNT_CAP - count($messages['items']), $messages['more']);
    }

    public function test_percent_and_underscore_in_the_log_search_are_literal(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        foreach (['a_b@example.test', 'axb@example.test', '100%@example.test'] as $recipient) {
            NotifyLog::create(['team_id' => $user->currentTeam->id, 'recipient' => $recipient, 'subject' => 'Hi', 'status' => 'sent']);
        }

        $component = Livewire::actingAs($user)->test(NotificationCenter::class)->set('search', 'a_b');
        $this->assertSame(['a_b@example.test'], $component->get('logs')->pluck('recipient')->all());

        $component->set('search', '100%');
        $this->assertSame(['100%@example.test'], $component->get('logs')->pluck('recipient')->all());
    }
}
