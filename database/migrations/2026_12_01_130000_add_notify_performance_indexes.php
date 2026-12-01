<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-6 (P-02, P-04, P-05, D-01): indexes for what runs on every page and every event, measured on a 50,000-row log.
 *
 *   notify_logs (team_id, created_at)                 the log list and search, newest first; "failed today"
 *   notify_logs (team_id, status, channel_id, sent_at) per-channel sent counts (index-only) on every dashboard view
 *   notify_logs (created_at)                          the daily retention prune
 *   notify_rules (team_id, trigger_event, is_active)  the rule lookup on every ingested event
 *   notify_inbound_events (created_at)                the retention prune and the stranded-event sweep
 *   notify_schedules (is_active, next_run_at)         the every-minute due-schedule read
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notify_logs', function (Blueprint $table) {
            $table->index(['team_id', 'created_at']);
            $table->index(['team_id', 'status', 'channel_id', 'sent_at'], 'notify_logs_team_status_channel_sent_index');
            $table->index('created_at');
        });

        Schema::table('notify_rules', function (Blueprint $table) {
            $table->index(['team_id', 'trigger_event', 'is_active']);
        });

        Schema::table('notify_inbound_events', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('notify_schedules', function (Blueprint $table) {
            $table->index(['is_active', 'next_run_at']);
        });
    }

    public function down(): void
    {
        Schema::table('notify_logs', function (Blueprint $table) {
            $table->dropIndex(['team_id', 'created_at']);
            $table->dropIndex('notify_logs_team_status_channel_sent_index');
            $table->dropIndex(['created_at']);
        });
        Schema::table('notify_rules', fn (Blueprint $table) => $table->dropIndex(['team_id', 'trigger_event', 'is_active']));
        Schema::table('notify_inbound_events', fn (Blueprint $table) => $table->dropIndex(['created_at']));
        Schema::table('notify_schedules', fn (Blueprint $table) => $table->dropIndex(['is_active', 'next_run_at']));
    }
};
