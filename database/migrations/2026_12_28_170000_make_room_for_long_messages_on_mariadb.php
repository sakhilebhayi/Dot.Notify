<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite keeps text of any length. On MariaDB a `text` column holds 64 KB and a message is stored encrypted, which almost doubles it, so a long
 * message that is accepted today would be refused there. A failure is recorded with up to 500 characters (Redactor::scrubError).
 * Nothing to do on SQLite, where these columns have no limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('notify_logs', function (Blueprint $table) {
            $table->longText('body_preview')->nullable()->change();
            $table->longText('body')->nullable()->change();
            $table->string('failure_reason', 500)->nullable()->change();
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->longText('data')->change();
        });
    }

    public function down(): void
    {
        // Nothing: the narrower columns could cut what is stored by then.
    }
};
