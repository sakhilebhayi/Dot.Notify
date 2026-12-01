<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (S-04): an event name that is not in the catalogue belongs to the first platform that sent it, so one platform
 * cannot fire rules a company set up for another platform's events. Filled from what each platform has already sent
 * (the earliest inbound event per name), so nothing that works today is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notify_event_owners', function (Blueprint $table) {
            $table->id();
            $table->string('event', 150)->unique();
            $table->string('platform', 40);
            $table->timestamps();
        });

        $earliest = DB::table('notify_inbound_events')
            ->whereNotNull('platform')
            ->whereNull('notify_webhook_id')
            ->whereNotNull('trigger_event')
            ->selectRaw('trigger_event, min(id) as id')
            ->groupBy('trigger_event')
            ->pluck('id');

        foreach ($earliest->chunk(500) as $ids) {
            $rows = DB::table('notify_inbound_events')->whereIn('id', $ids->all())->get(['trigger_event', 'platform']);

            DB::table('notify_event_owners')->insertOrIgnore($rows->map(fn ($row) => [
                'event' => mb_substr((string) $row->trigger_event, 0, 150),
                'platform' => mb_substr((string) $row->platform, 0, 40),
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notify_event_owners');
    }
};
