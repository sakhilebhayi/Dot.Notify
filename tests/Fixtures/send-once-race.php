<?php

/*
 * For the MariaDB rehearsal: six processes at the same moment bring in the same event, and six try to send the same message. It may be sent once.
 * SQLite has one writer at a time, so the test suite cannot show this. It commits rows: never for a real database.
 *
 *   php tests/Fixtures/send-once-race.php                              (starts the processes and counts)
 *   php tests/Fixtures/send-once-race.php <event|message> <id> <start> (one of them)
 */

use App\Models\NotifyChannel;
use App\Models\NotifyInboundEvent;
use App\Models\NotifyLog;
use App\Models\NotifyRule;
use App\Models\NotifyTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\Notify\EventIngestor;
use App\Services\NotifyDispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'null', 'mail.default' => 'array']);

if (isset($argv[1])) {
    $subject = $argv[1] === 'event' ? Team::findOrFail((int) $argv[2]) : NotifyLog::withoutGlobalScopes()->findOrFail((int) $argv[2]);
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    if ($subject instanceof Team) {
        [, $replay] = app(EventIngestor::class)->ingest($subject, [
            'platform' => 'race', 'event' => 'race.started', 'idempotency_key' => 'the-same', 'recipient' => ['email' => 'race@example.test'], 'data' => [],
        ]);
        echo $replay ? 'replay' : 'new';
    } else {
        app(NotifyDispatcher::class)->dispatch($subject);
        echo count(app('mailer')->getSymfonyTransport()->messages()) === 0 ? 'left alone' : 'sent';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, int $id): array
{
    $start = sprintf('%.4F', microtime(true) + 2);
    $all = array_map(fn (): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $id, $start]), range(1, 6));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.mb_substr($p->getOutput().$p->getErrorOutput(), 0, 300), $all));
    ksort($said);

    return $said;
}

$bad = 0;
for ($round = 1; $round <= 5; $round++) {
    $team = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
    $channel = NotifyChannel::withoutGlobalScopes()->create(['team_id' => $team->id, 'name' => 'Race', 'type' => 'email', 'is_active' => true]);
    $template = NotifyTemplate::withoutGlobalScopes()->create(['team_id' => $team->id, 'name' => 'Race', 'slug' => 'race', 'channel_type' => 'email', 'subject' => 'Race', 'body' => 'Race', 'is_active' => true]);
    NotifyRule::withoutGlobalScopes()->create([
        'team_id' => $team->id, 'name' => 'Race', 'trigger_event' => 'race.started', 'channel_id' => $channel->id, 'template_id' => $template->id, 'is_active' => true,
    ]);

    $events = six('event', $team->id);
    $logs = NotifyLog::withoutGlobalScopes()->where('team_id', $team->id)->get();
    $ok = $events === ['new' => 1, 'replay' => 5] && $logs->count() === 1 && NotifyInboundEvent::withoutGlobalScopes()->where('team_id', $team->id)->count() === 1;

    $messages = $logs->isEmpty() ? [] : six('message', $logs->first()->id);
    $log = $logs->first()?->fresh();
    $ok = $ok && $messages === ['left alone' => 5, 'sent' => 1] && $log->status === 'sent' && (int) $log->attempts === 1;

    $bad += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ')."round {$round}: event ".json_encode($events).', message '.json_encode($messages).", now {$log?->status} after {$log?->attempts} attempt(s)\n";
}
exit($bad === 0 ? 0 : 1);
