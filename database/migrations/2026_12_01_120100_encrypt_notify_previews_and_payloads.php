<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (D-02): what a message said (notify_logs.body_preview) and what a platform sent (notify_inbound_events.payload)
 * are personal information about the recipient; both are now encrypted at rest, like notify_logs.body already was.
 * payload becomes a text column first (ciphertext is not JSON). Idempotent: a value that already decrypts is left
 * alone. Needs APP_KEY. down() does not decrypt (that would undo the protection).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notify_inbound_events', function (Blueprint $table) {
            $table->longText('payload')->change();
        });

        $this->encryptColumn('notify_logs', 'body_preview');
        $this->encryptColumn('notify_inbound_events', 'payload');
    }

    public function down(): void
    {
        // Intentionally a no-op.
    }

    private function encryptColumn(string $table, string $column): void
    {
        DB::table($table)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    $value = (string) $row->{$column};

                    try {
                        Crypt::decryptString($value);

                        continue; // already encrypted
                    } catch (DecryptException) {
                        // plaintext: encrypt below
                    }

                    DB::table($table)->where('id', $row->id)->update([$column => Crypt::encryptString($value)]);
                }
            });
    }
};
