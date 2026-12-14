<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T7 (Notify walk): a template made from a starter message keeps the event the starter was written for, so the rule
 * form can fill in "Trigger Event" when that template is chosen. Nullable, no default: every existing template is left
 * as it is, and a template written by hand has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notify_templates', function (Blueprint $table) {
            $table->string('trigger_event')->nullable()->after('channel_type');
        });
    }

    public function down(): void
    {
        Schema::table('notify_templates', function (Blueprint $table) {
            $table->dropColumn('trigger_event');
        });
    }
};
