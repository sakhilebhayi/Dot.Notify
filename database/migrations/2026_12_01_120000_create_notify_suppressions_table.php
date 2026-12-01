<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (E-01, R-04): addresses that must not be emailed again, whether or not the person has a Dot.Notify account.
 * Only a SHA-256 of the lower-cased address is kept (POPIA: the list itself holds no address).
 *
 *   team_id null  every company; otherwise that company only
 *   event   ''    every event; otherwise that event (or catalogue family, e.g. "projects.*")
 *   reason        unsubscribed (the person asked) | hard_bounce (the mail server said the mailbox does not exist)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notify_suppressions', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64);
            $table->foreignId('team_id')->nullable()->constrained('teams')->cascadeOnDelete();
            $table->string('event', 150)->default('');
            $table->string('reason', 20);
            $table->timestamps();
            $table->unique(['email_hash', 'team_id', 'event']);
            $table->index('email_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notify_suppressions');
    }
};
